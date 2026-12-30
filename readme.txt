=== CronEngine: Missed Schedule Fix and Cron Scheduler ===
Contributors: cronengine
Tags: missed schedule, scheduled posts, cron, wp-cron, scheduler
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fix the "Missed schedule" error: publish late scheduled posts automatically, see which cron tasks are overdue, and find out why.

== Description ==

Does your post list say "Missed schedule"? WordPress only checks for scheduled posts and tasks when someone loads a page. On a quiet site, behind a page cache, or when your host blocks the request, posts stay unpublished, and emails, backups and WooCommerce tasks wait.

This plugin fixes the missed posts, shows you what is late, and tells you why. No account needed.

**Free tools, without an account**

* **Publish missed posts automatically.** A scheduled post, page or product that misses its time is published on a visit a few minutes later. It keeps its original date.
* **Publish now.** See every post that missed its schedule and publish one, or all of them, with a click.
* **See your cron tasks.** Every scheduled task of WordPress and your plugins, when it runs next, and which ones are overdue. Run the overdue ones with one click.
* **Find the cause.** A plain answer to "does cron work on my site?": cron turned off in wp-config.php, a password or firewall in the way, a server that cannot reach itself, or simply too few visitors. With what to do about it.
* **It remembers.** Opening your admin starts cron, so by the time you look everything seems fine. The plugin remembers how late cron ran in the last 7 days.
* **Site Health.** The same check in Tools, Site Health.

**Remove the cause: run cron on a real schedule**

Publishing missed posts still needs a visit that reaches WordPress. To stop depending on visits, have wp-cron.php called on a schedule. A cron job at your host can do that. If you do not have one, connect the plugin to CronEngine, a hosted cron service with a free plan:

* **One click to set up.** Click Connect, sign in or create a free account, and you are back in WordPress with cron running. No wp-config.php edits, no server crontab.
* **On time.** As often as your plan's monthly runs allow: every 5 minutes fits the free plan, and every minute fits every paid plan.
* **Alerts.** You get an email when your site stops answering, and one when it is back.
* **Safety net.** If CronEngine ever stops calling, WordPress goes back to running cron on visits by itself, so nothing is skipped.

Connecting is optional. Deactivating the plugin puts WordPress back exactly as it was.

== External services ==

This plugin connects your site to CronEngine (https://cronengine.com), a hosted cron and monitoring service run by Furora BV, Belgium. Using it is optional. The plugin sends nothing to CronEngine until an administrator clicks "Connect to CronEngine". Everything else in the plugin runs on your own site: to find out whether cron works, it only requests your site's own `wp-cron.php`, as WordPress does itself.

What is sent, and when:

* **When you click Connect:** your browser is sent to cronengine.com with this site's address, its name, the plugin version, and a random one-time value used to finish the connection securely. You sign in or create an account there.
* **When the connection finishes, when you open Tools, CronEngine, or change the interval:** the plugin asks CronEngine for this site's status or sends the new interval, using the site's own key.
* **When you disconnect or delete the plugin:** the plugin tells CronEngine to delete this site's cron job.
* **From CronEngine to your site:** CronEngine requests `wp-cron.php` on the interval you chose. It records the HTTP status and timing of each request, and the response only when a request fails.

No visitor data, content, or personal data about your users is sent.

* Terms of Service: https://cronengine.com/terms
* Privacy Policy: https://cronengine.com/privacy-policy

== Installation ==

1. Install and activate the plugin. From then on, a scheduled post that misses its time is published automatically.
2. Go to Tools, CronEngine to see posts that were late already, your scheduled tasks, and how cron runs on your site.
3. Optional: click Connect to CronEngine there to run cron on a real schedule.

== Frequently Asked Questions ==

= Why does WordPress say "Missed schedule"? =

WordPress has no clock of its own. It looks for due posts when someone loads a page, and then calls its own wp-cron.php. Without visits, with a page cache that answers them, or with that call blocked, the post stays scheduled in the past. Tools, CronEngine tells you which of these it is on your site.

= Do I need a CronEngine account? =

No for the tools: publishing missed posts, the list of tasks and finding the cause all work without one. Yes for having CronEngine call your site on a schedule. The free plan's 10,000 runs a month cover one site every 5 minutes, and no card is needed.

= Will it suddenly publish old posts that I forgot about? =

No. Automatic publishing only handles posts that are due after it was turned on. Posts that were late already are listed, and wait until you click Publish now.

= Can I turn automatic publishing off? =

Yes, under Tools, CronEngine. If you update from version 1.0 it is off until you turn it on.

= Can a post be published twice, by WordPress and by this plugin? =

No. Both wait for each other, so emails and social posts for a new article go out once.

= Does it slow down my site? =

No. It looks for missed posts at most once every 5 minutes, with one small query at the end of a page view.

= My event calendar uses future dates. Are those published? =

A plugin that keeps posts with a future date does so by removing WordPress's own publishing for that kind of post. This plugin sees that and leaves them alone.

= Does it work on shared hosting? =

Yes. Nothing is installed on the server. When you connect, CronEngine calls your site over HTTPS like a visitor would.

= What happens if CronEngine is down, or my account ends? =

The plugin notices when CronEngine has not called for a while and lets WordPress run cron on page views again, as it did before. When CronEngine calls again, it switches back.

= I already set DISABLE_WP_CRON in wp-config.php. =

That is fine, CronEngine still runs cron. The only difference is that the safety net cannot switch visitor cron back on while that line is there. The plugin page tells you when this applies.

= Does it work with WooCommerce and Action Scheduler? =

Yes. Action Scheduler runs from WP-Cron, so its queue is processed on CronEngine's schedule.

= I copy sites to staging, or build new sites from a template. =

That is safe. A copy takes the original's connection along in its database, but the plugin notices that the address changed. On the copy it never uses that connection: WordPress runs cron on visits as usual, and Tools, CronEngine offers to connect the copy as a site of its own. Disconnecting or deleting the plugin on a copy never touches the original.

= I moved my site to a new address. =

Tools, CronEngine shows that the address changed. Choose "Remove the old connection and connect this site": the old address's cron job is deleted in CronEngine and the new address is connected in the same step.

= Does it work on multisite? =

Yes. Every site has its own Tools, CronEngine page. Automatic publishing and connecting are set per site. Deleting the plugin cleans up every site in the network.

= My host blocks requests to wp-cron.php. =

Some security plugins and firewalls block it. Allow requests with the user agent "CronEngine-Dispatcher", or from 45.9.188.216.

== Screenshots ==

1. Posts that missed their schedule, with Publish now, and why it happened.
2. When all is well: one answer, and the rest folded away.
3. Every scheduled task, with the late ones first.
4. When connected: how often your site is called, and the last results.

== Changelog ==

= 1.1.1 =
* Changed: the page under Tools, CronEngine is simpler. It starts with one plain answer, and the list of tasks is folded away unless something is late.
* Changed: clearer words, without terms you need to look up.
* Changed: when the last call from CronEngine failed, the page says so at the top.

= 1.1.0 =
* New: works without an account.
* New: scheduled posts that miss their time are published automatically. On for new installs; after an update from 1.0 you turn it on under Tools, CronEngine.
* New: a list of missed scheduled posts, with Publish now and Publish all.
* New: a list of all scheduled tasks, with the overdue ones first and a button to run them.
* New: a plain answer to whether cron works on this site, what is wrong, and how late it ran in the last 7 days.
* Changed: Site Health reports whether scheduled posts and tasks run on time. It no longer asks you to connect.
* Changed: the reminder to connect on the Dashboard is gone. A notice now only shows when posts missed their time.
* Fixed: deleting the plugin on a multisite now cleans up and disconnects every site.

= 1.0.2 =
* Slower intervals for quiet sites: every 2 hours and every 3 hours, when your plan offers them.
* Hover an interval to see how many runs a month it uses, handy when one plan covers several sites.

= 1.0.1 =
* Copied and moved sites are recognised. A staging copy or a site built from a template no longer uses the original's connection, and disconnecting or deleting the plugin there never touches the original.
* A moved site can remove its old connection and connect its new address in one step.
* Site Health and the dashboard reminder say when a site is a copy.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.1.1 =
A simpler, clearer page under Tools, CronEngine.

= 1.1.0 =
Fixes "Missed schedule": publish late posts with one click or automatically, and see why cron runs late. No account needed.

= 1.0.2 =
New slower intervals (every 2 and 3 hours) for quiet sites, and the runs each interval uses.

= 1.0.1 =
Safe for staging copies and sites built from a template: a copy never uses or disconnects the original site's connection.
