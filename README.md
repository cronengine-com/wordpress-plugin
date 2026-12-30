# CronEngine: Missed Schedule Fix and Cron Scheduler

Publishes scheduled posts that missed their time, lists every cron task with the overdue ones first, and says why cron runs late. All of that works without an account.

It can also run WP-Cron on a real schedule. [CronEngine](https://cronengine.com/wordpress-cron?utm_source=github&utm_medium=readme) calls your site's `wp-cron.php` on time, and the plugin stops page views from starting cron.

The plugin's page for users is [readme.txt](readme.txt), which is what wordpress.org shows.

## Without an account

- **Missed posts** (`CronEngine_Posts`). At the end of a request, at most once every 5 minutes, one query looks for posts that are still `future` two minutes after their date. Only post types whose `_future_post_hook` is still attached count, and automatically only posts due after the switch was turned on.
- **Never twice.** A late visitor starts WordPress's cron and this check at the same moment. Both take the same lock (an `INSERT IGNORE` in `wp_options`) before they publish a post, through `publish_future_post` at priority 9 and 11.
- **The verdict** (`CronEngine_Health`). Requests `wp-cron.php` through WordPress's own `cron_request` filter, with a fixed word instead of a lock, so it answers without running anything. Each real cron run notes how long the oldest task had waited, kept for 7 days.

## Connected

1. **Connect.** Tools, CronEngine, Connect. The admin is sent to CronEngine with the site URL, a random `state` and a PKCE challenge (S256), signs in or signs up, and picks an interval.
2. **Come back.** CronEngine creates a cron job for `https://site/wp-cron.php?doing_wp_cron` and redirects to the plugin page with a one-time code. The plugin trades the code and its PKCE verifier for a site key (`cew_...`) and stores it in `wp_options`.
3. **Run.** While connected, the plugin removes `add_action( 'init', 'wp_cron' )`, so page views no longer start cron. Nothing is written to `wp-config.php`.
4. **Safety net.** Every call from CronEngine (recognised by its `X-CronEngine-Execution-ID` header) is noted. If none arrives for two intervals plus 30 minutes, and at least an hour, the hook is left alone and visitors run cron again until CronEngine is back.

The site key can only read and change this site's job in CronEngine. Disconnecting, from either side, deletes the job and ends the key.

## Files

| File | What it does |
|---|---|
| `cronengine.php` | Plugin header and bootstrap |
| `includes/class-cronengine-state.php` | The stored key and connection state |
| `includes/class-cronengine-api.php` | Calls to `https://cronengine.com/api/v1/wordpress/` |
| `includes/class-cronengine-cron.php` | Turns off the visitor trigger, notes CronEngine's calls, the safety net |
| `includes/class-cronengine-posts.php` | Finds and publishes missed posts, with the lock |
| `includes/class-cronengine-health.php` | Scheduled tasks, delays, the test of wp-cron.php and the verdict |
| `includes/class-cronengine-admin.php` | Tools, CronEngine: connect, status, interval, disconnect |
| `includes/class-cronengine-tools.php` | The rest of that page: verdict, missed posts, tasks, and the notice about missed posts |
| `includes/class-cronengine-site-health.php` | Site Health check |
| `uninstall.php` | Deletes the job in CronEngine and every option the plugin wrote, on every site of a network |
| `.wordpress-org/` | Icon, banners and screenshots for the wordpress.org page (not in the zip) |

## Build

```
php -d extension=zip bin/build.php
```

Writes `dist/cronengine.zip`, ready for Plugins, Add New, Upload.

## Testing against another CronEngine

Define the address in `wp-config.php`:

```php
define( 'CRONENGINE_APP_URL', 'https://staging.example.com' );
```

CronEngine refuses to call private addresses, so the site itself has to be reachable from the internet.

## License

GPLv2 or later. See [LICENSE](LICENSE).
