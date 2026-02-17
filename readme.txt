=== GF MailChimp Unsubscriber ===
Contributors: rfsdev
Tags: gravity forms, mailchimp, unsubscribe, email marketing
Requires at least: 5.6
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Designate Gravity Forms checkbox choices as MailChimp unsubscribe triggers.

== Description ==

GF MailChimp Unsubscriber extends Gravity Forms when the Gravity Forms MailChimp Add-On is installed. It allows site admins to designate specific checkbox choices across any Gravity Form as "unsubscribe triggers" — so that when a form is submitted, the submitter is unsubscribed from selected MailChimp audiences (lists).

= Features =

* Scan all Gravity Forms to find checkbox fields and individual choices.
* Enable any checkbox choice as an unsubscribe trigger.
* Choose the trigger condition: unsubscribe when checked OR when unchecked.
* Select which MailChimp audiences to unsubscribe from (specific lists or all lists).
* Pick the email field used to identify the subscriber.
* Uses the MailChimp API credentials already configured in the GF MailChimp Add-On — no separate API key needed.
* Graceful error handling — form submissions are never blocked by unsubscribe failures.

= Requirements =

* Gravity Forms (2.5+)
* Gravity Forms MailChimp Add-On
* PHP 7.4+

== Installation ==

1. Upload the `gf-mailchimp-unsubscriber` folder to `/wp-content/plugins/`.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Go to **Forms > MailChimp Unsubscriber** to configure unsubscribe rules.

== Changelog ==

= 1.0.0 =
* Initial release.
