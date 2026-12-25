=== WPBono RSVP Reminders ===
Contributors: renatobo
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 1.1.0
Requires Plugins: eventon-rsvp
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Send scheduled email reminders to EventON RSVP attendees.

== Description ==

Send scheduled email reminders to EventON RSVP attendees. See README.md for configuration and usage details.

== Installation ==

Install EventON and EventON RSVP, then activate this plugin. Configure reminder timing and content under Settings > RSVP Reminders.

== Changelog ==

= 1.1.0 =
* Requires WordPress 7.2 and PHP 8.4. Sites on older versions keep the previous release.
* Time reminders from the event's real start. EventON stores the wall-clock time and applies the event timezone; the sweep compared the stored value to the clock, so for an event outside UTC the lead was off by the timezone offset. A Pacific event stopped being eligible 7 to 8 hours before it started.
* Keep the sweep going when sending one reminder throws. A failure before the mail is handed over can retry; one during the handoff stays reserved.
* List reminders that failed three times or were interrupted on the settings screen, with a button to release them for the next sweep.
* Record why a reminder was skipped or failed in the activity log.
* Behaviour change since 1.0.4: a reminder is marked sent only after the mailer accepts it. Each try is reserved first in the new `_wpbono_reminder_attempts` post meta, and a confirmed failure is retried at most twice, at least an hour apart.
* Declare WordPress 7.2 compatibility.
* Prevent overlapping sweeps, page through all eligible records, clean up calendar callbacks and retry confirmed failures up to twice.
* Document the Plugins-screen Settings link and reminder scheduling.
