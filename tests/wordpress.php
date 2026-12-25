<?php
/** Run with wp eval-file tests/wordpress.php on a disposable transactional site. */
defined('WP_CLI') || exit;
global $wpdb;
$check = static function ($ok, $label) {
    if (!$ok) {
        throw new RuntimeException($label);
    }
};
$wpdb->query('START TRANSACTION');
try {
    $first = wpbono_rsvp_reminders_acquire_lock();
    $check(null !== $first, 'initial claim');
    $check(null === wpbono_rsvp_reminders_acquire_lock(), 'concurrent claim');
    $wpdb->update($wpdb->options, array('option_value' => '00000000000000000001:expired'),
        array('option_name' => WPBONO_RSVP_REMINDERS_LOCK));
    $second = wpbono_rsvp_reminders_acquire_lock();
    $check(null !== $second && $first !== $second, 'expired claim');
    wpbono_rsvp_reminders_release_lock($first);
    $check(null === wpbono_rsvp_reminders_acquire_lock(), 'old owner cannot release new claim');
    wpbono_rsvp_reminders_release_lock($second);
    $check(null !== wpbono_rsvp_reminders_acquire_lock(), 'release');

    foreach (array(false, true, 'exception') as $outcome) {
        $intercept = static function () use ($outcome) {
            if ('exception' === $outcome) {
                throw new RuntimeException('fixture interrupted');
            }
            return $outcome;
        };
        $attachment = static function () {
            throw new RuntimeException('Unexpected mailer invocation');
        };
        add_action('phpmailer_init', $attachment);
        add_filter('pre_wp_mail', $intercept, PHP_INT_MAX);
        try {
            $result = wpbono_rsvp_reminders_mail_with_cleanup('fixture@example.invalid', 'Fixture', '', array(), $attachment);
            $check($result === $outcome, 'mail result');
        } catch (RuntimeException $error) {
            $check('exception' === $outcome && 'fixture interrupted' === $error->getMessage(), 'interrupted mail');
        } finally {
            remove_filter('pre_wp_mail', $intercept, PHP_INT_MAX);
        }
        $check(false === has_action('phpmailer_init', $attachment), 'attachment cleanup');
    }
    echo 'PASS WordPress ' . get_bloginfo('version') . " lease and mail cleanup\n";
} finally {
    $wpdb->query('ROLLBACK');
}
