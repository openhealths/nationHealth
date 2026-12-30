# Laravel Reverb

Broadcasting is optional. See the [README](../README.md#real-time-updates) for local setup and instructions for disabling broadcasting.

## Production with Nginx and Supervisor

This example runs Laravel, the workers, Reverb and Nginx on one Linux host. Browsers connect to `wss://mis.example.com:443`. Nginx terminates TLS and forwards WebSocket connections to Reverb on the loopback interface. Workers publish directly to Reverb over local HTTP.

### Configure the environment

Generate separate production credentials once with `php artisan reverb:install` or provision `REVERB_APP_ID`, `REVERB_APP_KEY` and `REVERB_APP_SECRET` through your deployment environment. Replace `mis.example.com` with the application's public hostname.

```dotenv
BROADCAST_CONNECTION=reverb
QUEUE_CONNECTION=database

# Reverb listener
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080

# Laravel and queue workers
REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http

# Browser connection
REVERB_ALLOWED_ORIGINS=mis.example.com
VITE_REVERB_HOST=mis.example.com
VITE_REVERB_PORT=443
VITE_REVERB_SCHEME=https
```

`REVERB_ALLOWED_ORIGINS` defaults to the hostname in `APP_URL`. For multiple origins, list hostnames separated by commas without spaces, schemes or ports. The page supplies the public app key to Echo. Keep `REVERB_APP_SECRET` server-side.

Set `VITE_REVERB_*` in the environment that builds the frontend, including CI if applicable. Build the assets and cache Laravel configuration and routes before starting the processes:

```bash
npm ci
npm run build
php artisan config:cache
php artisan route:cache
```

### Proxy WebSocket connections

Add this location inside the application's existing HTTPS `server` block. Laravel handles `/broadcasting/auth` through PHP-FPM. Port `8080` stays private.

```nginx
location /app/ {
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "Upgrade";
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_read_timeout 600s;
}
```

Run `sudo nginx -t` and, if validation succeeds, `sudo systemctl reload nginx`.

### Supervise Reverb

Save the following as `/etc/supervisor/conf.d/ohealth-reverb.conf`. Adjust the PHP binary, paths and user to match the server. Configure the [queue workers](../README.md#supervisor) separately. Workers deliver broadcasts on `default` and process synchronization jobs on `sync`.

```ini
[program:ohealth-reverb]
command=/usr/bin/php /var/www/ohealth/artisan reverb:start
directory=/var/www/ohealth
user=www-data
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
redirect_stderr=true
stdout_logfile=/var/www/ohealth/storage/logs/reverb.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=5
stopwaitsecs=60
```

Load the configuration and confirm Reverb and the workers show `RUNNING`:

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status
```

If workers were already running when you enabled broadcasting, run `php artisan queue:restart` so they load the new configuration. Supervisor starts their replacements automatically.

### Deploy updates

Rebuild the frontend when `VITE_REVERB_*` changes. Refresh the configuration and route caches and gracefully restart both services after deployment:

```bash
php artisan config:cache
php artisan route:cache
php artisan queue:restart
php artisan reverb:restart
```

See [Laravel Reverb in production](https://laravel.com/docs/13.x/reverb#running-reverb-in-production) for scaling and server limits.

## Verify broadcasting

Reload the dashboard while signed in. In the browser console, check the WebSocket connection and then confirm that each expected private channel has `subscribed: true`:

```js
window.Echo.connectionStatus() // "connected"
```

```js
Object.entries(window.Echo.connector.channels).map(([name, channel]) => ({
    name,
    subscribed: channel.subscription.subscribed,
}))
```

Expect `private-App.Models.User.<id>` on pages with the notification bell. Look for `private-sync.<organization-id>` while a supported registry is tracking synchronization.

### Troubleshooting

- **Echo is missing:** Check that `BROADCAST_CONNECTION=reverb` and the Reverb app ID, key, secret and host are configured. Refresh the configuration and route caches and reload the page.
- **The socket connects but a channel stays unsubscribed:** Check that `/broadcasting/auth` returns HTTP 200 for that channel. The route requires a signed-in user with a verified email. Organization channels also require an eHealth session for the selected organization.
- **Subscriptions succeed but updates do not arrive:** Confirm the workers process `default,sync`, restart any workers still using the old configuration and check the Reverb log for connection errors.

## How it works

The notification bell and open submissions share `private-App.Models.User.<id>`. After a local result commits, `EHealthSubmissionUpdated` sends only the local submission ID to the submitter. A matching screen reads the saved result through Livewire. It also checks on subscription and reconnection to catch missed updates. This applies to Compositions, episodes, encounters, procedures and diagnostic reports.

For Compositions, the worker verifies the document and, for an ERLN retry, the new integration result before reporting success. Review and document screens track pending creation and signing attempts. The patient registry also tracks cancellations and ERLN retries.

During synchronization, the page subscribes to `private-sync.<organization-id>`. Events carry only an entity name or batch ID. Livewire checks the saved status on subscription, on reconnection and every 30 seconds while work is pending.

Organization imports can span several batches. Organization details, connections, divisions, healthcare services, equipment, employees, employee requests, roles, declarations, contracts and contract requests recheck their saved status and any required dependencies before enabling **Sync** or **Retry**.

Patient registries with live updates and the patient summary follow the matching patient's batches, including replacement batches. Summary sections can finish independently. Local lists refresh from storage; automatic button updates leave open eHealth search results in place without repeating the search.
