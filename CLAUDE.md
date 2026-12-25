# WPBono RSVP Reminders — Agent Notes

Operational memory for contributors touching this plugin. `AGENTS.md` is a
symlink to this file so other agent toolchains find the same notes.

## What this is

Scheduled reminder emails for EventON RSVP attendees on DROC
(Ducati Riders of Orange County, `drocdesmo.com`). EventON sells a "Reminders"
add-on; it is not licensed here, so this fills that gap and stays configurable
without touching plugin files.

It exists as a **separate plugin, not theme code**, by explicit decision
(2026-08-09): reminders are behaviour the site owner configures and can switch
off, and a cron that mails members should not vanish because a theme changed.
The WPBono FSE theme owns the *transactional* RSVP emails (confirmation and
update notice) via its `eventon/templates/email/rsvp/` overrides. This plugin
owns the *scheduled* ones. That line is the architecture.

- Plugin slug / directory: **`wpbono-rsvp-reminders`**. This is the upgrade key
  WordPress uses to recognise an installed copy. Never rename it: a rename
  installs a second plugin beside the first and orphans its settings.
- Hard dependency on **EventON core** (`EventON`, `EVO()`) *and* the **EventON
  RSVP add-on** (`EVO_RSVP_CPT`, `EVORS_Event`, `EVORS()`). Checked by two
  functions, not one: `..._has_eventon_core()` exists so the notice can say
  which of the two is missing, and `..._has_eventon()` requires both. Every path
  is guarded on the latter. Core is a dependency in its own right because the
  mailer wraps every reminder in `EVO()->get_email_part()`.
  Only the add-on is in the `Requires Plugins` header: core installs into a
  directory named `eventON`, and WordPress drops any dependency slug that is not
  lowercase-and-hyphens. Do not "fix" that by renaming anything.
- Soft dependency on the **WPBono FSE theme** for `wpbono_fse_theme_event_ics()`
  (the calendar invitation builder). Guarded with `function_exists`; without the
  theme, reminders still send, just without an attached invite, and the settings
  screen says so.

## Layout

```
wpbono-rsvp-reminders.php   plugin header, cron (un)scheduling, dependency notice
includes/settings.php       Settings -> RSVP Reminders, and the "Receive updates" default flip
includes/event-meta.php     per-event lead override + off switch on the event edit screen
includes/scheduler.php      the hourly sweep: who is due, who has had one
includes/mailer.php         composing and sending one reminder
```

## Who gets a reminder

Two conditions, both required (the second is a setting, on by default):

1. RSVP status is **Yes** (`rsvp` meta == `y`). Maybe and No never get one.
2. **"Receive updates about event"** is Yes (`updates` meta == `yes`).

EventON ships that second field defaulting to **No**, so in practice almost
nobody opted in and the reminder audience was near empty. The plugin flips the
default to Yes for *new* RSVPs through EventON's own
`evors_form_fields_array` filter (see `class-form.php:489`, where the field is
built with `'value' => ($RR && $RR->get_updates() ? 'yes' : 'no')`). An existing
RSVP being edited keeps whatever that person chose — do not "fix" that, it would
silently re-consent people who declined.

## Scheduling model

- Cron hook `wpbono_rsvp_reminders_tick`, **hourly**, not daily. WP-Cron only
  runs when the site gets traffic, so a daily schedule drifts and can skip a day
  on a quiet night.
- Each tick asks **"what is due now that hasn't gone yet"**, never "what falls
  in this hour". A window-based check would silently drop reminders whenever
  cron ran late. A late or repeated tick is therefore harmless.
- Use the unique database option name `wpbono_rsvp_reminders_running` to
  claim the 15-minute sweep lease. Release only the matching owner. Stop
  starting new sends with less than a minute of lease time left.
- The schedule **self-heals** on `admin_init`: a database restore or another
  plugin's over-broad `wp_clear_scheduled_hook` can drop the entry without the
  plugin being deactivated, and reminders would stop with no symptom.
- The sent marker (`_wpbono_reminder_sent` on the RSVP post) is
  `array( repeat index => array( lead times in days ) )`. Write it only on successful mail submission.
  Reserve each occurrence and lead in `_wpbono_reminder_attempts` first.
  Explicit failure allows up to two retries at least an hour apart. Never
  replay an interrupted handoff automatically. Reset both maps on reschedule.
  `wpbono_rsvp_reminders_send()` never throws: an error while composing returns
  false (retryable), an error inside `wp_mail()` returns null (reserved). The
  settings screen lists exhausted and interrupted entries and releases them
  under the sweep lease, so a running sweep's own reservation is never cleared.
  Before occurrence support the marker was a flat array of lead times; that
  format is still read, as occurrence 0, so an upgrade does not re-mail everyone
  already reminded. Do not drop that fallback.
- Dry runs never write real sent markers; repeated previews are safe and do not consume real eligibility. Old dry-run markers cannot be distinguished from real sends and are not cleared automatically.
- Schedule metadata writes capture the prior effective occurrence starts through WordPress pre-metadata filters. Post-write hooks clear only indices that moved or disappeared, in stable batches across all attendees. Appending dates and changing end times preserve unchanged indices. Direct SQL edits bypass these hooks.
- A **first run close to an event** sends only the shortest lead that is already
  past, not every one of them an hour apart.
- Limit each tick to 25 attempts by default (`wpbono_rsvp_reminders_max_per_tick`).
  Scan 200 events or 500 attendees per page in ascending ID order. Keep
  unprocessed records eligible for the next sweep.
- Run `php tests/scheduler.php`. On a disposable transactional WordPress site
  with the plugin active, `wp eval-file tests/wordpress.php` checks lock
  ownership and attachment cleanup with mail intercepted.

## Query shape

`fields => 'ids'` queries return from `WP_Query` *before* it primes any caches
(`class-wp-query.php:3326`), so passing `update_post_meta_cache` alongside them
does nothing at all. Where the sweep then reads meta off those IDs it calls
`wpbono_rsvp_reminders_prime_meta()` explicitly; without it every read is its
own query. Don't "tidy" that back into a query arg.

The edit screen's reminded-count is a `found_posts` count, not a fetch-and-tally
loop. It must **not** set `no_found_rows`, which is precisely what suppresses
`found_posts`.

## Repeating events

EventON keeps only the **first** occurrence's start in `evcal_srow`; the series
lives in `repeat_intervals`, a map of repeat index to `array(start, end)` in raw
unix. An RSVP records which occurrence it is for in its own `repeat_interval`
meta, absent meaning 0.

So the sweep cannot filter events on `evcal_srow` alone: a weekly ride that
began last year would never be selected again even though occurrence 40 is next
Saturday. Repeating events are pulled in on the `evcal_repeat` flag and narrowed
per occurrence in PHP, and eligible attendees are matched on `repeat_interval`
(occurrence 0 also matching empty and missing, as EventON does in
`class-event_rsvp.php:510`).

`wpbono_rsvp_reminders_is_repeating()` mirrors `EVO_Event::is_repeating_event()`:
the flag alone is not enough, a single-entry interval map is a one-off event
that once had repeats.

`evcal_srow` and `repeat_intervals` are **not** real unix times. EventON stores
the event's wall-clock time written as if it were UTC and converts it with the
event timezone (`EVO_Event::__get_tz_based_unix()`). Never compare a stored
value to `time()`: pass it through `wpbono_rsvp_reminders_real_start()` first,
which resolves the timezone the way `EVO_Event::get_timezone_key()` does
(`_evo_tz`, then the EventON site timezone when `evo_tzo_all` is on, then UTC).
The candidate query stays on the stored value and selects a day wide. The
reschedule reset compares stored values to each other, which needs no
conversion; a timezone-only change does not reset markers.

## Lead times

- Site-wide default in Settings, plus an optional second (shorter) reminder.
- Any event overrides it on its own edit screen (`_wpbono_reminder_lead_days`),
  or opts out entirely (`_wpbono_reminder_disabled`).
- The second reminder is ignored unless it is **shorter** than the primary,
  otherwise the two collapse onto the same moment.
- If someone already had a reminder at a *shorter* lead, a longer one is
  suppressed: nobody wants "in 7 days" arriving after "tomorrow".

## Email

- Wrapped in `EVO()->get_email_part('header'/'footer')` so it matches the
  confirmation the attendee already has. Note those parts are **not** theme
  overridable: EventON builds their path as
  `TEMPLATEPATH . '/' . 'eventon' . 'templates/email/'`, missing a slash, so it
  looks for a directory called `eventontemplates`. Branding has to live inside
  the table, not in the wrapper.
- Logo is chosen in Settings (`logo_id`, an **attachment ID**, never a URL, so a
  domain change doesn't break every email). The theme decides the default and
  owns the file: this plugin calls `wpbono_fse_theme_email_logo_url()` and feeds
  the administrator's choice back through the theme's
  `wpbono_fse_theme_email_logo` filter. **No literal theme asset paths here** —
  reaching into `assets/img/email-logo.png` by string is what that replaced,
  because the theme renaming its file used to strip the logo with nothing
  connecting the two. Hooking the filter (rather than resolving the logo in the
  mailer) is also what makes one setting drive **all three** RSVP emails, not
  just the reminder.
- Do **not** switch to the Site Logo: it is a white SVG
  (`DROC_tagline_white_horizontal-white.svg`), no mail client renders SVG, and
  white would be invisible on the white card anyway.
- Validation is enforced in `wpbono_rsvp_reminders_sanitize_logo_id()`, not in
  the media modal: the modal filters the library, but what posts is only an ID.
  SVG is **refused** with its own message (the Site Logo being an SVG makes it
  the likely first pick, so silence would be baffling); WebP is **accepted with
  a warning** because Outlook on Windows won't render it, which is why the
  theme's bundled file is PNG though it ships WebP elsewhere; the resolved URL
  must be absolute http(s), since it loads from a phone's mail client. The modal
  is deliberately *narrower* than the server: it offers JPEG and PNG only.
- That sanitize callback runs from `sanitize_option`, so it fires on **every**
  update of the settings option, cron and frontend included. Anything in it that
  touches `wp-admin/includes/` has to be guarded with `function_exists` —
  `add_settings_error()` already is. This bit once. Note the corollary: the
  callback is registered on `admin_init`, so an `update_option()` from cron or
  the frontend bypasses validation entirely. Don't write this option from there.
- The invite is attached via `phpmailer_init` + `addStringAttachment`, never
  `wp_mail`'s attachments array. That array takes file paths only, and the .ics
  names the attendee, so writing it under `uploads/` would expose member email
  addresses at a guessable URL.
- Same UID and a climbing SEQUENCE as the confirmation's invite, so a reminder
  **revises** the attendee's calendar entry rather than duplicating it. This is
  what corrects their calendar when an event moves.

### The invitation builder lives in the theme, and is shared

`wpbono_fse_theme_event_ics($event, $rsvp, $organizer)` is defined in the
**WPBono FSE theme's `functions.php`**, not here. Three emails call it:

| sender | owner |
| --- | --- |
| RSVP confirmation | theme, via `wpbono_fse_theme_attach_rsvp_ics` |
| RSVP update notice | theme, same filter |
| Scheduled reminder | this plugin, `includes/mailer.php`, behind `function_exists` |

This plugin only sends reminders, but it does **not** build its own invite, and
should not start. All three deliberately emit the same
`UID:evo-rsvp-<rsvpID>@host` and share the `SEQUENCE` counter in
`_wpbono_ics_sequence` on the RSVP post. That is precisely what makes a reminder
*revise* the attendee's existing calendar entry rather than adding a duplicate,
and what corrects their calendar when an event moves. Forking the builder here
would drift: a different UID puts a second event on someone's calendar, a stale
SEQUENCE makes the revision silently ignored.

The consequence runs the other way too: **a change to that theme function
changes the email this plugin sends**, with nothing here to flag it. If the
theme is swapped or deactivated, reminders still go out, just with no invite
attached, and the settings screen says as much.

If the coupling ever needs breaking, moving the builder into this plugin only
inverts the problem (confirmations would then depend on a reminders plugin being
active). A third shared plugin is the clean answer; duplication is not.

## Known trade, already accepted

Gmail shows Yes/Maybe/No on `METHOD:REQUEST` invitations despite
`ATTENDEE;RSVP=FALSE`. Those clicks send an iMIP reply that EventON cannot
parse, so an answer changed in Gmail never reaches the RSVP list. The site stays
the source of truth for the roster. Decided 2026-08-09; do not "fix" it by
adding a reply parser without discussing it first.

## Environment notes

Machine-specific setup (the local Docker stack, its container names, and the
upstream gotchas found while debugging against it) lives in `LOCAL-DEV.md`,
which is gitignored. This repository is public, so keep paths, container names
and credentials out of this file.

## Scheduling tests

Run `php tests/scheduler.php`. CI runs it on PHP 8.4 and 8.5. The harness uses real scheduler functions with storage/hooks and transport doubles; it is not an EventON runtime integration test.

## GitHub releases after PR merge

`AGENTS.md` is a symlink to `CLAUDE.md`; keep it that way. Release automation is in `.github/workflows/release.yml`.

For the next release:

1. Update the plugin header and `WPBONO_RSVP_REMINDERS_VERSION` to the same new `X.Y.Z` version.
2. Update the README changelog and add `release-notes/X.Y.Z.md` containing `## New Features`, `## Improvements`, and `## Bug Fixes` (use `- None.` where appropriate).
3. Open a PR into `main`, run the tests/package checks, and apply the **`release` label before merging**. The label is explicit authorization for automatic publication when that PR merges.
4. Merge the PR. The **Release merged PR** workflow validates the merged PR through GitHub’s API, runs reusable CI against its exact merge commit, verifies version/notes and main ancestry, builds/inspects the ZIP, creates annotated `vX.Y.Z`, and publishes the ZIP and SHA-256 checksum with the checked-in notes. A draft is published only after asset upload succeeds.
5. Read back the release and asset checksum. A green PR alone does not prove publishing succeeded.

Ordinary PRs without `release`, and closed unmerged PRs, do not publish. Adding the label after merge does not trigger a release. For an eligible merged PR, manually run **Release merged PR** with `pr_number` to retry. The label must still be present. A matching existing tag may be reused only if it points to that merge commit. Existing releases (including incomplete drafts) are never overwritten automatically: inspect them and explicitly resolve any draft/partial upload before retrying. Never delete or move a published version tag to retry.

The workflow tags and publishes in the same run: tags pushed with `GITHUB_TOKEN` do not start a separate tag-push workflow. There is no separate automatic tag-push publishing path. Do not create/push a release tag by hand for this normal workflow. No PAT or additional secret is required; only the final publishing job has `contents: write`.

Automation-only PRs need no new plugin version or `release` label unless they intentionally publish a new plugin package. To introduce the workflow, merge its unlabelled setup PR first; the next labelled version PR can use it. Local test commands: `php tests/scheduler.php`, `python3 tests/release.py`, `bash build.sh`, `python3 .github/scripts/check-package.py`.
