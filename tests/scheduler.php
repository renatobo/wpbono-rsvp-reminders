<?php
/** Scheduler regression harness. WordPress storage/hooks are in-memory doubles. */
error_reporting(E_ALL);
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);
define('WPBONO_RSVP_REMINDERS_CRON', 'tick');
$GLOBALS['hooks'] = array();
function add_action($name, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][$name][] = $callback; }
function add_filter($name, $callback, $priority = 10, $args = 1) { add_action($name, $callback); }
function get_post_meta($id, $key, $single = true) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function get_post_type($id) { return $GLOBALS['types'][$id] ?? ''; }
function update_meta_cache($type, $ids) {}
function maybe_unserialize($value) { return $value; }
function get_the_title($id) { return "Event $id"; }
function wpbono_rsvp_reminders_setting($name) { return $GLOBALS['settings'][$name] ?? ''; }
function wpbono_rsvp_reminders_event_disabled($id) { return false; }
function wpbono_rsvp_reminders_lead_days($id) { return 7; }
function wpbono_rsvp_reminders_log(...$args) {}
function wpbono_rsvp_reminders_send($rsvp, $event, $lead) {
    $result = $GLOBALS['result'] ?? true;
    if ($result === 'interrupt') { throw new RuntimeException('interrupted'); }
    // Mail transport is isolated; dry runs record previews instead of emails.
    $GLOBALS[wpbono_rsvp_reminders_setting('dry_run') === 'yes' ? 'previews' : 'emails'][] = array($rsvp, $event, $lead);
    return $result;
}
function mutate_meta($operation, $id, $key, $value = '') {
    $filter = $operation . '_post_metadata';
    foreach ($GLOBALS['hooks'][$filter] ?? array() as $callback) {
        $callback(null, $id, $key, $value, false);
    }
    if ($operation === 'delete') { unset($GLOBALS['meta'][$id][$key]); }
    else { $GLOBALS['meta'][$id][$key] = $value; }
    $action = array('update' => 'updated', 'add' => 'added', 'delete' => 'deleted')[$operation] . '_post_meta';
    foreach ($GLOBALS['hooks'][$action] ?? array() as $callback) { $callback(1, $id, $key, $value); }
}
function update_post_meta($id, $key, $value) { mutate_meta('update', $id, $key, $value); return true; }
function delete_post_meta($id, $key) { mutate_meta('delete', $id, $key); }
function matches_meta($id, $clause) {
    if (isset($clause['key'])) {
        if (($clause['compare'] ?? '') === 'NOT EXISTS') { return !isset($GLOBALS['meta'][$id][$clause['key']]); }
        if (($clause['compare'] ?? '') === 'EXISTS') { return isset($GLOBALS['meta'][$id][$clause['key']]); }
        if (($clause['compare'] ?? '') === '<=') { return (int) get_post_meta($id, $clause['key']) <= $clause['value']; }
        if (($clause['compare'] ?? '') === '>=') { return (int) get_post_meta($id, $clause['key']) >= $clause['value']; }
        return (string) get_post_meta($id, $clause['key']) === (string) $clause['value'];
    }
    $results = array();
    foreach ($clause as $key => $part) { if ($key !== 'relation') { $results[] = matches_meta($id, $part); } }
    return ($clause['relation'] ?? 'AND') === 'OR' ? in_array(true, $results, true) : !in_array(false, $results, true);
}
function get_posts($args) {
    $ids = array();
    foreach ($GLOBALS['types'] as $id => $type) {
        if ($type === $args['post_type'] && matches_meta($id, $args['meta_query'])) { $ids[] = $id; }
    }
    sort($ids);
    return array_slice($ids, (($args['paged'] ?? 1) - 1) * $args['posts_per_page'], $args['posts_per_page']);
}
function wp_generate_uuid4() { return 'uuid'; }
/** EventON's settings accessor, reduced to the two timezone options the sweep reads. */
function EVO() {
    return (object) array('cal' => new class {
        public function check_yn($field, $tab = '') { return ($GLOBALS['evo_options'][$field] ?? '') === 'yes'; }
        public function get_prop($field, $tab = '') { return $GLOBALS['evo_options'][$field] ?? ''; }
    });
}
/** The sweep lease, reduced to free or held. */
$GLOBALS['wpdb'] = new class {
    public $options = 'options';
    public function prepare($query, ...$args) { return $query; }
    public function query($query) { return 0 === strpos($query, 'INSERT') && empty($GLOBALS['lease_held']) ? 1 : 0; }
    public function delete($table, $where) {}
};
require dirname(__DIR__) . '/includes/scheduler.php';
function same($expected, $actual) {
    if ($expected !== $actual) { throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)); }
}
function fixture($repeating = false) {
    $GLOBALS['result'] = true;
    $GLOBALS['meta'] = array(1 => array('evcal_srow' => 1100000));
    $GLOBALS['types'] = array(1 => 'ajde_events');
    $GLOBALS['settings'] = array('dry_run' => 'no', 'second_lead_days' => 1, 'require_updates_optin' => 'yes');
    $GLOBALS['emails'] = $GLOBALS['previews'] = $GLOBALS['wpbono_rsvp_reminders_previous_schedule'] = array();
    $GLOBALS['evo_options'] = array();
    $GLOBALS['lease_held'] = false;
    if ($repeating) {
        $GLOBALS['meta'][1]['evcal_repeat'] = 'yes';
        $GLOBALS['meta'][1]['repeat_intervals'] = array(0 => array(1100000, 1103600), 1 => array(1200000, 1203600));
    }
    attendee(10);
}
function attendee($id, $ri = null, $sent = array()) {
    $GLOBALS['types'][$id] = 'evo-rsvp';
    $GLOBALS['meta'][$id] = array('e_id' => 1, 'rsvp' => 'y', 'updates' => 'yes', WPBONO_RSVP_REMINDERS_META_SENT => $sent);
    if ($ri !== null) { $GLOBALS['meta'][$id]['repeat_interval'] = $ri; }
}
$tests = array(
    'candidate scan crosses the 200 event boundary' => function () {
        fixture();
        for ($i = 100; $i < 300; $i++) {
            $GLOBALS['types'][$i] = 'ajde_events';
            $GLOBALS['meta'][$i] = array('evcal_srow' => 1100000);
        }
        same(array_merge(array(1), range(100, 299)), iterator_to_array(wpbono_rsvp_reminders_candidate_events(1050000, 2000000)));
    },
    'attendee scan reaches an unsent record after 500 sent records' => function () {
        fixture();
        for ($i = 10; $i < 510; $i++) { attendee($i, null, array(1)); }
        attendee(510);
        $budget = 1;
        wpbono_rsvp_reminders_process_event(1, 1050000, 2000000, $budget);
        same(array(array(510, 1, 1)), $GLOBALS['emails']);
        same(0, $budget);
    },
    'confirmed failure retries only after an hour and success clears state' => function () {
        fixture(); $GLOBALS['result'] = false;
        wpbono_rsvp_reminders_process_event(1, 1050000, 2000000);
        same(array(), wpbono_rsvp_reminders_sent_map(10));
        $GLOBALS['result'] = true;
        wpbono_rsvp_reminders_process_event(1, 1053599, 2000000);
        same(1, count($GLOBALS['emails']));
        wpbono_rsvp_reminders_process_event(1, 1053600, 2000000);
        same(2, count($GLOBALS['emails']));
        same(array(1), wpbono_rsvp_reminders_sent_leads(10));
        same('', get_post_meta(10, WPBONO_RSVP_REMINDERS_ATTEMPTS));
    },
    'three failures stop until a reschedule' => function () {
        fixture(); $GLOBALS['result'] = false;
        for ($i = 0; $i < 5; $i++) {
            wpbono_rsvp_reminders_process_event(1, 1050000 + $i * 3600, 2000000);
        }
        same(3, count($GLOBALS['emails']));
        same(array(), wpbono_rsvp_reminders_sent_map(10));
        update_post_meta(1, 'evcal_srow', 1105000);
        same('', get_post_meta(10, WPBONO_RSVP_REMINDERS_ATTEMPTS));
    },
    'interrupted handoff is never retried automatically' => function () {
        fixture(); $GLOBALS['result'] = 'interrupt';
        wpbono_rsvp_reminders_process_event(1, 1050000, 2000000);
        $GLOBALS['result'] = true;
        wpbono_rsvp_reminders_process_event(1, 1053600, 2000000);
        same(array(), $GLOBALS['emails']);
        same(array(), wpbono_rsvp_reminders_sent_map(10));
    },
    'a throw while sending one reminder does not stop the sweep' => function () {
        fixture(); attendee(11); attendee(12); $GLOBALS['result'] = 'interrupt';
        $budget = 25;
        wpbono_rsvp_reminders_process_event(1, 1050000, 2000000, $budget);
        same(22, $budget);
        same(array(0 => array(1 => array('count' => 1, 'next' => PHP_INT_MAX))), get_post_meta(12, WPBONO_RSVP_REMINDERS_ATTEMPTS));
    },
    'a Pacific event is timed from its real start, not the stored wall-clock value' => function () {
        // Stored 1100000 is the wall-clock time; in Los Angeles in January the event really starts 8 hours later.
        fixture(); $GLOBALS['meta'][1]['_evo_tz'] = 'America/Los_Angeles';
        same(1128800, wpbono_rsvp_reminders_real_start(1, 1100000));
        // 1040000 is within a day of the stored value but not of the real start: only the 7-day lead is due.
        wpbono_rsvp_reminders_process_event(1, 1040000, 2000000);
        same(array(array(10, 1, 7)), $GLOBALS['emails']);
        // An hour after the stored value the event has not started, so the 1-day reminder still goes.
        wpbono_rsvp_reminders_process_event(1, 1103600, 2000000);
        same(array(array(10, 1, 7), array(10, 1, 1)), $GLOBALS['emails']);
        same(array(1), iterator_to_array(wpbono_rsvp_reminders_candidate_events(1103600, 2000000)));
        // Once it has really started, nothing more is sent.
        attendee(11);
        wpbono_rsvp_reminders_process_event(1, 1128800, 2000000);
        same(2, count($GLOBALS['emails']));
    },
    'a repeating Pacific event converts each occurrence' => function () {
        fixture(true); $GLOBALS['meta'][1]['_evo_tz'] = 'America/Los_Angeles';
        same(array(0 => 1128800, 1 => 1228800), wpbono_rsvp_reminders_occurrences(1, 1103600, 2000000));
    },
    'event timezone falls back as EventON does' => function () {
        fixture();
        same(1100000, wpbono_rsvp_reminders_real_start(1, 1100000));
        $GLOBALS['evo_options'] = array('evo_global_tzo' => 'America/Los_Angeles');
        same(1100000, wpbono_rsvp_reminders_real_start(1, 1100000));
        $GLOBALS['evo_options']['evo_tzo_all'] = 'yes';
        same(1128800, wpbono_rsvp_reminders_real_start(1, 1100000));
        $GLOBALS['meta'][1]['_evo_tz'] = 'Europe/Rome';
        same(1096400, wpbono_rsvp_reminders_real_start(1, 1100000));
        $GLOBALS['meta'][1]['_evo_tz'] = 'Not/AZone';
        same(1100000, wpbono_rsvp_reminders_real_start(1, 1100000));
    },
    'exhausted and interrupted reminders are listed and can be released' => function () {
        fixture(); attendee(11); $GLOBALS['result'] = false;
        for ($i = 0; $i < 3; $i++) { wpbono_rsvp_reminders_process_event(1, 1050000 + $i * 3600, 2000000); }
        same(array('exhausted', 'exhausted'), array_column(wpbono_rsvp_reminders_stuck_attempts(), 'state'));
        $GLOBALS['meta'][11][WPBONO_RSVP_REMINDERS_ATTEMPTS] = array(0 => array(1 => array('count' => 1, 'next' => PHP_INT_MAX)));
        same(array(
            array('rsvp' => 10, 'event' => 1, 'ri' => 0, 'lead' => 1, 'state' => 'exhausted'),
            array('rsvp' => 11, 'event' => 1, 'ri' => 0, 'lead' => 1, 'state' => 'interrupted'),
        ), wpbono_rsvp_reminders_stuck_attempts());

        // A reminder waiting for its hourly retry is not stuck.
        attendee(12); $GLOBALS['meta'][12][WPBONO_RSVP_REMINDERS_ATTEMPTS] = array(0 => array(1 => array('count' => 1, 'next' => 1060000)));
        same(2, count(wpbono_rsvp_reminders_stuck_attempts()));

        // Never while a sweep holds the lease: its own reservation looks the same.
        $GLOBALS['lease_held'] = true;
        same(null, wpbono_rsvp_reminders_reset_stuck_attempts());
        same(2, count(wpbono_rsvp_reminders_stuck_attempts()));

        $GLOBALS['lease_held'] = false;
        same(2, wpbono_rsvp_reminders_reset_stuck_attempts());
        same(array(), wpbono_rsvp_reminders_stuck_attempts());
        same(array(0 => array(1 => array('count' => 1, 'next' => 1060000))), get_post_meta(12, WPBONO_RSVP_REMINDERS_ATTEMPTS));
        $GLOBALS['result'] = true; $GLOBALS['emails'] = array();
        wpbono_rsvp_reminders_process_event(1, 1070000, 2000000);
        same(array(10, 11, 12), array_column($GLOBALS['emails'], 0));
    },
    'dry run then real run sends exactly once' => function () {
        fixture(); $GLOBALS['settings']['dry_run'] = 'yes';
        wpbono_rsvp_reminders_process_event(1, 1050000, 2000000);
        same(array(), wpbono_rsvp_reminders_sent_map(10)); same(1, count($GLOBALS['previews'])); same(array(), $GLOBALS['emails']);
        $GLOBALS['settings']['dry_run'] = 'no';
        wpbono_rsvp_reminders_process_event(1, 1050000, 2000000);
        wpbono_rsvp_reminders_process_event(1, 1050000, 2000000);
        same(array(array(10, 1, 1)), $GLOBALS['emails']);
    },
    'late first tick sends shortest due lead' => function () {
        fixture(); wpbono_rsvp_reminders_process_event(1, 1050000, 2000000);
        same(array(1), wpbono_rsvp_reminders_sent_leads(10));
    },
    'shorter reminder suppresses obsolete longer reminder' => function () {
        fixture(); attendee(10, null, array(0 => array(1)));
        wpbono_rsvp_reminders_process_event(1, 1050000, 2000000); same(array(), $GLOBALS['emails']);
    },
    'legacy flat markers are retained' => function () {
        fixture(); attendee(10, null, array(7));
        same(array(7), wpbono_rsvp_reminders_sent_leads(10));
        wpbono_rsvp_reminders_process_event(1, 1000000, 2000000); same(array(), $GLOBALS['emails']);
    },
    'budget resumes remaining attendees on next tick' => function () {
        fixture(); attendee(11); $budget = 1;
        wpbono_rsvp_reminders_process_event(1, 1050000, 2000000, $budget); same(0, $budget);
        $budget = 1; wpbono_rsvp_reminders_process_event(1, 1050000, 2000000, $budget);
        same(array(10, 11), array_column($GLOBALS['emails'], 0));
    },
    'No Maybe and opted out attendees excluded' => function () {
        fixture(); $GLOBALS['meta'][10]['rsvp'] = 'n'; attendee(11); $GLOBALS['meta'][11]['rsvp'] = 'm'; attendee(12); $GLOBALS['meta'][12]['updates'] = 'no';
        wpbono_rsvp_reminders_process_event(1, 1050000, 2000000); same(array(), $GLOBALS['emails']);
    },
    'repeat zero matches missing empty and zero indices only' => function () {
        fixture(true); attendee(11, ''); attendee(12, 0); attendee(13, 1);
        same(array(10, 11, 12), iterator_to_array(wpbono_rsvp_reminders_eligible_rsvps(1, 0)));
    },
    'append occurrence preserves all existing markers on first edit after upgrade' => function () {
        fixture(true); attendee(10, 0, array(0 => array(7), 1 => array(1)));
        $repeats = get_post_meta(1, 'repeat_intervals'); $repeats[2] = array(1300000, 1303600);
        update_post_meta(1, 'repeat_intervals', $repeats);
        same(array(0 => array(7), 1 => array(1)), wpbono_rsvp_reminders_sent_map(10));
    },
    'move one occurrence resets only that index' => function () {
        fixture(true); attendee(10, 1, array(0 => array(7), 1 => array(7)));
        $repeats = get_post_meta(1, 'repeat_intervals'); $repeats[1][0] += 3600;
        update_post_meta(1, 'repeat_intervals', $repeats);
        same(array(0 => array(7)), wpbono_rsvp_reminders_sent_map(10));
    },
    'end time edits preserve markers' => function () {
        fixture(true); attendee(10, 0, array(0 => array(7)));
        $repeats = get_post_meta(1, 'repeat_intervals'); $repeats[0][1] += 3600;
        update_post_meta(1, 'repeat_intervals', $repeats); same(array(7), wpbono_rsvp_reminders_sent_leads(10));
    },
    'one-off reschedule resets legacy markers' => function () {
        fixture(); attendee(10, null, array(7)); update_post_meta(1, 'evcal_srow', 1150000);
        same(array(), wpbono_rsvp_reminders_sent_map(10));
    },
    'repeating base timestamp change preserves unchanged repeat map' => function () {
        fixture(true); attendee(10, 0, array(0 => array(7))); update_post_meta(1, 'evcal_srow', 1150000);
        same(array(7), wpbono_rsvp_reminders_sent_leads(10));
    },
    'removed occurrence clears only its markers' => function () {
        fixture(true); attendee(10, 0, array(0 => array(7), 1 => array(7), 2 => array(7)));
        $repeats = get_post_meta(1, 'repeat_intervals'); $repeats[2] = array(1300000, 1303600);
        update_post_meta(1, 'repeat_intervals', $repeats); unset($repeats[1]);
        update_post_meta(1, 'repeat_intervals', $repeats); same(array(0 => array(7), 2 => array(7)), wpbono_rsvp_reminders_sent_map(10));
    },
    'reset reaches attendees beyond sweep cap including opted out' => function () {
        fixture(); for ($i = 10; $i < 515; $i++) { attendee($i, null, array(7)); $GLOBALS['meta'][$i]['updates'] = 'no'; }
        update_post_meta(1, 'evcal_srow', 1150000);
        for ($i = 10; $i < 515; $i++) { same(array(), wpbono_rsvp_reminders_sent_map($i)); }
    },
    'repeat flag removal resets affected later indices' => function () {
        fixture(true); attendee(10, 1, array(0 => array(7), 1 => array(7)));
        delete_post_meta(1, 'evcal_repeat'); same(array(0 => array(7)), wpbono_rsvp_reminders_sent_map(10));
    },
);
foreach ($tests as $name => $test) { $test(); echo "PASS: $name\n"; }
echo count($tests) . " scheduling tests passed\n";
