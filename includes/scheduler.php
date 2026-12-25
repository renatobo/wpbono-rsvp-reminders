<?php
/**
 * The hourly sweep: decide who is due a reminder, and mark who has had one.
 */

if (!defined('ABSPATH')) {
    exit;
}

const WPBONO_RSVP_REMINDERS_META_SENT = '_wpbono_reminder_sent';
const WPBONO_RSVP_REMINDERS_META_SIG = '_wpbono_reminder_last_start';
const WPBONO_RSVP_REMINDERS_LOCK = 'wpbono_rsvp_reminders_running';

const WPBONO_RSVP_REMINDERS_ATTEMPTS = '_wpbono_reminder_attempts';
const WPBONO_RSVP_REMINDERS_MAX_ATTEMPTS = 3;

// Batch sizes, not limits on the number of eligible records.
const WPBONO_RSVP_REMINDERS_EVENT_LIMIT = 200;
const WPBONO_RSVP_REMINDERS_RSVP_LIMIT = 500;

/**
 * Claim a 15-minute lease using the unique option name. All lock operations
 * go directly to the database so an object cache cannot arbitrate ownership.
 */
function wpbono_rsvp_reminders_acquire_lock(): ?string {
    global $wpdb;
    $now = time();
    $key = WPBONO_RSVP_REMINDERS_LOCK;
    $owner = sprintf('%020d:%s', $now + 15 * MINUTE_IN_SECONDS, wp_generate_uuid4());
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s",
        $key, sprintf('%020d:', $now)
    ));
    $claimed = $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
        $key, $owner
    ));
    return 1 === $claimed ? $owner : null;
}

function wpbono_rsvp_reminders_release_lock(string $owner): void {
    global $wpdb;
    $wpdb->delete($wpdb->options, array('option_name' => WPBONO_RSVP_REMINDERS_LOCK, 'option_value' => $owner));
}

/** A delayed tick catches up on reminders that are still due. */
function wpbono_rsvp_reminders_run() {
    if (!wpbono_rsvp_reminders_has_eventon()) {
        return;
    }
    if (wpbono_rsvp_reminders_setting('enabled') !== 'yes') {
        return;
    }
    $owner = wpbono_rsvp_reminders_acquire_lock();
    if (null === $owner) {
        return;
    }

    try {
        $now = time();
        $leads = wpbono_rsvp_reminders_lead_set();
        $lookahead = $now + (max($leads) * DAY_IN_SECONDS);
        $deadline = (int) substr($owner, 0, 20) - MINUTE_IN_SECONDS;
        // Limit inline mail work. Unprocessed records remain due next tick.
        $budget = (int) apply_filters('wpbono_rsvp_reminders_max_per_tick', 25);

        $events = wpbono_rsvp_reminders_candidate_events($now, $lookahead);
        foreach ($events as $event_id) {
            if ($budget <= 0 || time() >= $deadline) {
                break;
            }
            wpbono_rsvp_reminders_process_event($event_id, $now, $lookahead, $budget, $deadline);
        }

        if ($budget <= 0) {
            wpbono_rsvp_reminders_log('', '', 0, 'tick budget spent, resuming next hour');
        }
    } finally {
        try {
            wpbono_rsvp_reminders_log_flush();
        } finally {
            wpbono_rsvp_reminders_release_lock($owner);
        }
    }
}
add_action(WPBONO_RSVP_REMINDERS_CRON, 'wpbono_rsvp_reminders_run');

/**
 * Events that could have something due between now and the furthest lead time.
 *
 * A one-off event qualifies when its own start falls in the window. A repeating
 * one cannot be filtered that way: evcal_srow holds only the *first*
 * occurrence, so a weekly ride that began last year would never be selected
 * again even though occurrence 40 is next Saturday. Those are pulled in on the
 * repeat flag instead and narrowed down per occurrence in PHP.
 */
function wpbono_rsvp_reminders_candidate_events($now, $lookahead): Generator {
    // evcal_srow is wall-clock time, up to 14 hours either side of the real
    // moment. Select a day wide; occurrences() narrows on the real start.
    $now -= DAY_IN_SECONDS;
    $lookahead += DAY_IN_SECONDS;
    return wpbono_rsvp_reminders_scan_ids(array(
        'post_type'      => 'ajde_events',
        'post_status'    => 'publish',
        'posts_per_page' => WPBONO_RSVP_REMINDERS_EVENT_LIMIT,
        'fields'         => 'ids',
        'no_found_rows'  => true,
        'meta_query'     => array(
            'relation' => 'AND',
            array(
                'key'     => 'evcal_srow',
                'value'   => $lookahead,
                'compare' => '<=',
                'type'    => 'NUMERIC',
            ),
            array(
                'relation' => 'OR',
                array(
                    'key'     => 'evcal_srow',
                    'value'   => $now,
                    'compare' => '>=',
                    'type'    => 'NUMERIC',
                ),
                array(
                    'key'   => 'evcal_repeat',
                    'value' => 'yes',
                ),
            ),
        ),
    ));
}

/** Prime one page at a time and stop querying when the caller runs out of budget. */
function wpbono_rsvp_reminders_scan_ids(array $args): Generator {
    $args['orderby'] = 'ID';
    $args['order'] = 'ASC';
    $args['cache_results'] = false;
    $args['paged'] = 1;
    $last = 0;
    do {
        $ids = get_posts($args);
        wpbono_rsvp_reminders_prime_meta($ids);
        foreach ($ids as $id) {
            if ((int) $id <= $last) {
                wpbono_rsvp_reminders_log('', '', 0, 'Non-advancing reminder query stopped');
                return;
            }
            $last = (int) $id;
            yield $last;
        }
        ++$args['paged'];
    } while (count($ids) === $args['posts_per_page']);
}

/**
 * Prime the post meta cache for a set of IDs.
 *
 * update_post_meta_cache is not the way to do this after a fields=>ids query:
 * WP_Query returns before it is ever consulted, so passing it is inert and
 * reads as though priming had been considered and declined.
 */
function wpbono_rsvp_reminders_prime_meta($ids): void {
    if (!empty($ids)) {
        update_meta_cache('post', $ids);
    }
}

/**
 * The lead times in play site-wide, longest first.
 *
 * Per-event overrides can exceed these, so the lookahead built from this set is
 * a floor rather than a guarantee; an event with a longer override is simply
 * picked up once it enters the window, which is still before its own send time
 * as long as the override is under the site maximum of 60 days.
 */
function wpbono_rsvp_reminders_lead_set(): array {
    $leads = array((int) wpbono_rsvp_reminders_setting('lead_days'));
    $second = (int) wpbono_rsvp_reminders_setting('second_lead_days');
    if ($second > 0) {
        $leads[] = $second;
    }
    $leads[] = 60; // covers any per-event override, which is clamped to 60
    rsort($leads);
    return $leads;
}

/**
 * The occurrences of one event that start inside the window, as ri => start.
 *
 * A one-off event is occurrence 0 at evcal_srow. A repeating one is described
 * by repeat_intervals, a map of repeat index to array(start, end). Each stored
 * value is converted to the real moment before it is compared to the clock.
 */
function wpbono_rsvp_reminders_occurrences($event_id, $now, $lookahead): array {
    $occurrences = array();

    if (wpbono_rsvp_reminders_is_repeating($event_id)) {
        $repeats = maybe_unserialize(get_post_meta($event_id, 'repeat_intervals', true));
        foreach ((array) $repeats as $ri => $pair) {
            $start = wpbono_rsvp_reminders_real_start($event_id, is_array($pair) ? (int) ($pair[0] ?? 0) : 0);
            if ($start > $now && $start <= $lookahead) {
                $occurrences[(int) $ri] = $start;
            }
        }
        return $occurrences;
    }

    $start = wpbono_rsvp_reminders_real_start($event_id, (int) get_post_meta($event_id, 'evcal_srow', true));
    if ($start > $now && $start <= $lookahead) {
        $occurrences[0] = $start;
    }
    return $occurrences;
}

/**
 * The timezone EventON applies to one event's stored times.
 *
 * Mirrors EVO_Event::get_timezone_key(): the event's own _evo_tz, then the
 * EventON site timezone when it is applied to all events, then UTC.
 */
function wpbono_rsvp_reminders_event_timezone($event_id): DateTimeZone {
    $key = (string) get_post_meta($event_id, '_evo_tz', true);
    if ($key === '' && function_exists('EVO') && !empty(EVO()->cal) && EVO()->cal->check_yn('evo_tzo_all', 'evcal_1')) {
        $key = (string) EVO()->cal->get_prop('evo_global_tzo', 'evcal_1');
    }
    try {
        return new DateTimeZone($key !== '' ? $key : 'UTC');
    } catch (Throwable $error) {
        return new DateTimeZone('UTC');
    }
}

/**
 * The real moment an EventON start value stands for.
 *
 * EventON stores the event's wall-clock time written as if it were UTC and
 * converts it with the event timezone when it needs the actual moment
 * (EVO_Event::__get_tz_based_unix()). Comparing the stored value to time()
 * directly is hours off for every event outside UTC.
 */
function wpbono_rsvp_reminders_real_start($event_id, $stored): int {
    $stored = (int) $stored;
    if ($stored <= 0) {
        return 0;
    }
    $local = new DateTime(gmdate('Y-m-d H:i:s', $stored), wpbono_rsvp_reminders_event_timezone($event_id));
    return $local->getTimestamp();
}

/**
 * Mirrors EVO_Event::is_repeating_event(): the flag alone is not enough, a
 * single-entry interval map is a one-off event that once had repeats.
 */
function wpbono_rsvp_reminders_is_repeating($event_id): bool {
    if (get_post_meta($event_id, 'evcal_repeat', true) !== 'yes') {
        return false;
    }
    $repeats = maybe_unserialize(get_post_meta($event_id, 'repeat_intervals', true));
    return is_array($repeats) && count($repeats) > 1;
}

function wpbono_rsvp_reminders_process_event($event_id, $now, $lookahead, &$budget = null, $deadline = PHP_INT_MAX) {
    if (wpbono_rsvp_reminders_event_disabled($event_id)) {
        return;
    }

    $repeating = wpbono_rsvp_reminders_is_repeating($event_id);

    // Which lead times apply to this event: its own (or the site default),
    // plus the site-wide second reminder when one is configured.
    $leads = array(wpbono_rsvp_reminders_lead_days($event_id));
    $second = (int) wpbono_rsvp_reminders_setting('second_lead_days');
    if ($second > 0 && $second < $leads[0]) {
        $leads[] = $second;
    }

    foreach (wpbono_rsvp_reminders_occurrences($event_id, $now, $lookahead) as $ri => $start) {
        if (($budget !== null && $budget <= 0) || time() >= $deadline) {
            return;
        }

        $due = array();
        foreach ($leads as $lead) {
            if ($now >= ($start - ($lead * DAY_IN_SECONDS))) {
                $due[] = $lead;
            }
        }
        if (empty($due)) {
            continue;
        }

        // Longest lead first, so an attendee who has already had the short
        // reminder is never sent the long one afterwards.
        rsort($due);

        $rsvps = wpbono_rsvp_reminders_eligible_rsvps($event_id, $repeating ? $ri : null);
        foreach ($rsvps as $rsvp_id) {
            if (($budget !== null && $budget <= 0) || time() >= $deadline) {
                return;
            }

            $sent = wpbono_rsvp_reminders_sent_leads($rsvp_id, $ri);

            // Nothing has gone yet and several leads are already past: this is
            // a first run close to the event. Only the most recent lead still
            // means anything, and sending the rest would fire the whole ladder
            // an hour apart.
            $candidates = empty($sent) ? array(min($due)) : $due;

            foreach ($candidates as $lead) {
                if (in_array($lead, $sent, true)) {
                    continue;
                }

                // If they already had a reminder at a shorter lead, an older one
                // is moot: nobody wants "in 7 days" after "tomorrow".
                if (!empty($sent) && min($sent) <= $lead) {
                    continue;
                }

                if (wpbono_rsvp_reminders_setting('dry_run') === 'yes') {
                    wpbono_rsvp_reminders_send($rsvp_id, $event_id, $lead);
                } elseif (!wpbono_rsvp_reminders_attempt($rsvp_id, $event_id, $ri, $lead, $sent, $now)) {
                    break;
                }
                if ($budget !== null) {
                    $budget--;
                }
                break; // one email per attendee per occurrence per tick
            }
        }
    }
}

/**
 * Reserve before handing off to mail. Only an explicit false result permits
 * retry. An interruption leaves an unresolved reservation, avoiding duplicates.
 * Return whether this call consumed a delivery attempt.
 */
function wpbono_rsvp_reminders_attempt($id, $event_id, $ri, $lead, $sent, $now): bool {
    $key = WPBONO_RSVP_REMINDERS_ATTEMPTS;
    $state = get_post_meta($id, $key, true);
    $state = is_array($state) ? $state : array();
    $prior = $state[$ri][$lead] ?? array();
    $count = (int) ($prior['count'] ?? 0);
    if ($count >= WPBONO_RSVP_REMINDERS_MAX_ATTEMPTS || ($prior['next'] ?? 0) > $now) {
        return false;
    }

    $state[$ri][$lead] = array('count' => ++$count, 'next' => PHP_INT_MAX);
    if (!update_post_meta($id, $key, $state)) {
        wpbono_rsvp_reminders_log(get_the_title($event_id), '', $lead, 'Could not reserve reminder');
        return false;
    }

    try {
        $result = wpbono_rsvp_reminders_send($id, $event_id, $lead);
    } catch (Throwable $error) {
        // Nobody can tell whether the mail left. Keep the reservation, as for
        // any other interrupted handoff, and let the sweep reach everyone else.
        wpbono_rsvp_reminders_log(get_the_title($event_id), '', $lead, 'Reminder interrupted: ' . get_class($error));
        return true;
    }
    if (true === $result) {
        $sent[] = $lead;
        wpbono_rsvp_reminders_mark_sent($id, $ri, $sent);
        // Keep the reservation if the sent marker could not be persisted.
        if (in_array($lead, wpbono_rsvp_reminders_sent_leads($id, $ri), true)) {
            unset($state[$ri][$lead]);
            if (empty($state[$ri])) {
                unset($state[$ri]);
            }
        }
    } elseif (false === $result) {
        $state[$ri][$lead]['next'] = $now + HOUR_IN_SECONDS;
        if ($count >= WPBONO_RSVP_REMINDERS_MAX_ATTEMPTS) {
            wpbono_rsvp_reminders_log(get_the_title($event_id), '', $lead, 'Reminder retry limit reached');
        }
    }

    if ($state) {
        update_post_meta($id, $key, $state);
    } else {
        delete_post_meta($id, $key);
    }
    return true;
}

/**
 * Reminders that will not go out on their own: the retry limit was reached, or
 * a handoff to the mailer never reported back. Returns one row per RSVP,
 * occurrence and lead.
 */
function wpbono_rsvp_reminders_stuck_attempts(): array {
    $stuck = array();
    $ids = wpbono_rsvp_reminders_rsvp_ids(array(
        array('key' => WPBONO_RSVP_REMINDERS_ATTEMPTS, 'compare' => 'EXISTS'),
    ));
    foreach ($ids as $rsvp_id) {
        $state = get_post_meta($rsvp_id, WPBONO_RSVP_REMINDERS_ATTEMPTS, true);
        foreach (is_array($state) ? $state : array() as $ri => $leads) {
            foreach (is_array($leads) ? $leads : array() as $lead => $entry) {
                $interrupted = PHP_INT_MAX === ($entry['next'] ?? 0);
                if ($interrupted || (int) ($entry['count'] ?? 0) >= WPBONO_RSVP_REMINDERS_MAX_ATTEMPTS) {
                    $stuck[] = array(
                        'rsvp'  => (int) $rsvp_id,
                        'event' => (int) get_post_meta($rsvp_id, 'e_id', true),
                        'ri'    => (int) $ri,
                        'lead'  => (int) $lead,
                        'state' => $interrupted ? 'interrupted' : 'exhausted',
                    );
                }
            }
        }
    }
    return $stuck;
}

/**
 * Make stuck reminders eligible again. Holds the sweep lease so a running
 * sweep's own in-flight reservation is never mistaken for a stuck one.
 * Returns the number cleared, or null when a sweep is running.
 */
function wpbono_rsvp_reminders_reset_stuck_attempts(): ?int {
    $owner = wpbono_rsvp_reminders_acquire_lock();
    if (null === $owner) {
        return null;
    }
    try {
        $stuck = wpbono_rsvp_reminders_stuck_attempts();
        foreach ($stuck as $row) {
            $state = get_post_meta($row['rsvp'], WPBONO_RSVP_REMINDERS_ATTEMPTS, true);
            unset($state[$row['ri']][$row['lead']]);
            if (empty($state[$row['ri']])) {
                unset($state[$row['ri']]);
            }
            if ($state) {
                update_post_meta($row['rsvp'], WPBONO_RSVP_REMINDERS_ATTEMPTS, $state);
            } else {
                delete_post_meta($row['rsvp'], WPBONO_RSVP_REMINDERS_ATTEMPTS);
            }
        }
        return count($stuck);
    } finally {
        wpbono_rsvp_reminders_release_lock($owner);
    }
}

/**
 * Lead times already sent to one attendee for one occurrence.
 *
 * The marker is array( repeat index => array( lead days ) ). Before occurrence
 * support it was a flat array of lead days, which is read here as occurrence 0
 * so an upgrade does not re-send to everyone already reminded.
 */
function wpbono_rsvp_reminders_sent_leads($rsvp_id, $ri = 0): array {
    $sent = wpbono_rsvp_reminders_sent_map($rsvp_id);
    return isset($sent[(int) $ri]) ? array_map('intval', $sent[(int) $ri]) : array();
}

function wpbono_rsvp_reminders_sent_map($rsvp_id): array {
    $sent = get_post_meta($rsvp_id, WPBONO_RSVP_REMINDERS_META_SENT, true);
    if (!is_array($sent) || empty($sent)) {
        return array();
    }
    // Pre-occurrence format: a flat list of lead times.
    if (!is_array(reset($sent))) {
        return array(0 => array_map('intval', $sent));
    }
    return $sent;
}

function wpbono_rsvp_reminders_mark_sent($rsvp_id, $ri, $leads) {
    $sent = wpbono_rsvp_reminders_sent_map($rsvp_id);
    $sent[(int) $ri] = array_values(array_unique(array_map('intval', $leads)));
    update_post_meta($rsvp_id, WPBONO_RSVP_REMINDERS_META_SENT, $sent);
}

/**
 * Attendees eligible for a reminder on this event, optionally for one
 * occurrence of it.
 *
 * Always limited to a Yes RSVP. The "Receive updates about event" opt-in is an
 * additional filter, on by default, because that is the consent the attendee
 * actually gave for mail beyond their confirmation.
 *
 * $ri null means "every RSVP on this event regardless of occurrence", which is
 * what a one-off event wants: filtering those by repeat_interval would drop an
 * RSVP carrying a stray value.
 */
function wpbono_rsvp_reminders_eligible_rsvps($event_id, $ri = null) {
    $meta_query = array(
        'relation' => 'AND',
        array('key' => 'e_id', 'value' => $event_id),
        array('key' => 'rsvp', 'value' => 'y'),
    );

    if (wpbono_rsvp_reminders_setting('require_updates_optin') === 'yes') {
        $meta_query[] = array('key' => 'updates', 'value' => 'yes');
    }

    if ($ri !== null) {
        $meta_query[] = wpbono_rsvp_reminders_ri_clause($ri);
    }

    return wpbono_rsvp_reminders_rsvp_ids($meta_query);
}

/**
 * Occurrence 0 covers RSVPs saved before the event repeated, which have no
 * repeat_interval meta at all. EventON matches the same three ways.
 */
function wpbono_rsvp_reminders_ri_clause($ri) {
    if ((int) $ri !== 0) {
        return array('key' => 'repeat_interval', 'value' => (int) $ri);
    }
    return array(
        'relation' => 'OR',
        array('key' => 'repeat_interval', 'value' => '0'),
        array('key' => 'repeat_interval', 'value' => ''),
        array('key' => 'repeat_interval', 'compare' => 'NOT EXISTS'),
    );
}

function wpbono_rsvp_reminders_rsvp_ids($meta_query): Generator {
    return wpbono_rsvp_reminders_scan_ids(array(
        'post_type'      => 'evo-rsvp',
        'post_status'    => 'any',
        'posts_per_page' => WPBONO_RSVP_REMINDERS_RSVP_LIMIT,
        'fields'         => 'ids',
        'no_found_rows'  => true,
        'meta_query'     => $meta_query,
    ));
}

/**
 * Effective occurrence starts, using the same one-off/repeat rules as the sweep.
 * Snapshot before a metadata write so upgrades need no historical-state migration.
 */
function wpbono_rsvp_reminders_schedule_starts($event_id): array {
    if (!wpbono_rsvp_reminders_is_repeating($event_id)) {
        return array(0 => (int) get_post_meta($event_id, 'evcal_srow', true));
    }
    $starts = array();
    $repeats = maybe_unserialize(get_post_meta($event_id, 'repeat_intervals', true));
    foreach ($repeats as $ri => $pair) {
        $starts[(int) $ri] = is_array($pair) ? (int) ($pair[0] ?? 0) : 0;
    }
    return $starts;
}

/**
 * Capture existing data before WordPress adds, updates or deletes schedule meta.
 * No persisted snapshot is needed: even the first edit after upgrade has old data.
 * The marker signature from older versions is deliberately not used to infer which
 * occurrence moved, since its hash cannot recover individual starts.
 */
function wpbono_rsvp_reminders_before_schedule_change($check, $post_id, $meta_key, $value, $extra) {
    if ($check !== null || !in_array($meta_key, array('evcal_srow', 'repeat_intervals', 'evcal_repeat'), true)
        || get_post_type($post_id) !== 'ajde_events') {
        return $check;
    }
    $GLOBALS['wpbono_rsvp_reminders_previous_schedule'][$post_id] = wpbono_rsvp_reminders_schedule_starts($post_id);
    return $check;
}
add_filter('update_post_metadata', 'wpbono_rsvp_reminders_before_schedule_change', 10, 5);
add_filter('add_post_metadata', 'wpbono_rsvp_reminders_before_schedule_change', 10, 5);
add_filter('delete_post_metadata', 'wpbono_rsvp_reminders_before_schedule_change', 10, 5);

/**
 * Reset only markers whose repeat index changed start or disappeared.
 * End-time-only edits and appended occurrences preserve existing reminders.
 * Process every attendee in stable batches, including opted-out RSVPs, so no
 * stale marker survives solely because the first batch holds only 500 rows.
 */
function wpbono_rsvp_reminders_reset_on_reschedule($meta_id, $post_id, $meta_key, $meta_value) {
    if (!in_array($meta_key, array('evcal_srow', 'repeat_intervals', 'evcal_repeat'), true)
        || get_post_type($post_id) !== 'ajde_events'
        || !isset($GLOBALS['wpbono_rsvp_reminders_previous_schedule'][$post_id])) {
        return;
    }
    $previous = $GLOBALS['wpbono_rsvp_reminders_previous_schedule'][$post_id];
    unset($GLOBALS['wpbono_rsvp_reminders_previous_schedule'][$post_id]);
    $current = wpbono_rsvp_reminders_schedule_starts($post_id);
    $changed = array();
    foreach ($previous as $ri => $start) {
        if (!array_key_exists($ri, $current) || $current[$ri] !== $start) {
            $changed[] = $ri;
        }
    }
    if (empty($changed)) {
        return;
    }
    $page = 1;
    do {
        $ids = get_posts(array(
            'post_type' => 'evo-rsvp',
            'post_status' => 'any',
            'posts_per_page' => WPBONO_RSVP_REMINDERS_RSVP_LIMIT,
            'paged' => $page++,
            'orderby' => 'ID',
            'order' => 'ASC',
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_query' => array(array('key' => 'e_id', 'value' => $post_id)),
        ));
        wpbono_rsvp_reminders_prime_meta($ids);
        foreach ($ids as $rsvp_id) {
            $attempts = get_post_meta($rsvp_id, WPBONO_RSVP_REMINDERS_ATTEMPTS, true);
            if (is_array($attempts)) {
                $remaining = array_diff_key($attempts, array_fill_keys($changed, true));
                if (!$remaining) {
                    delete_post_meta($rsvp_id, WPBONO_RSVP_REMINDERS_ATTEMPTS);
                } elseif ($remaining !== $attempts) {
                    update_post_meta($rsvp_id, WPBONO_RSVP_REMINDERS_ATTEMPTS, $remaining);
                }
            }
            $sent = wpbono_rsvp_reminders_sent_map($rsvp_id);
            $updated = array_diff_key($sent, array_fill_keys($changed, true));
            if ($updated !== $sent) {
                if (empty($updated)) {
                    delete_post_meta($rsvp_id, WPBONO_RSVP_REMINDERS_META_SENT);
                } else {
                    update_post_meta($rsvp_id, WPBONO_RSVP_REMINDERS_META_SENT, $updated);
                }
            }
        }
    } while (count($ids) === WPBONO_RSVP_REMINDERS_RSVP_LIMIT);
}
add_action('updated_post_meta', 'wpbono_rsvp_reminders_reset_on_reschedule', 10, 4);
add_action('added_post_meta', 'wpbono_rsvp_reminders_reset_on_reschedule', 10, 4);
add_action('deleted_post_meta', 'wpbono_rsvp_reminders_reset_on_reschedule', 10, 4);
