# Nation Health
Health Information System (Медична інформаційна система)
## License & copyright
The software is distributed under [GPL version 3](https://www.gnu.org/licenses/gpl-3.0.en.html). Copyright &copy; 2026 Vitalii Bezsheiko
## Requirements
* PHP 8.5+
* PostgreSQL 17.5+
    - Other SQL databases also supported, full list at [Laravel Documentation](https://laravel.com/docs/13.x/database)
* Access to the [eHealth API](https://docs-preprod.ehealth.gov.ua/medical-events/description/introduction)
* [Composer](https://getcomposer.org), [npm](https://www.npmjs.com), [git](https://git-scm.com)
## Installation for development
### Git
```
git clone https://github.com/openhealths/nationHealth mis-dev
git clone  mis-dev
cd mis-dev
git checkout dev
composer install
npm install
npm run build
cp .env.example .env
```
### Environment variables
Before starting the application, see example of the [environment variables configuration](.env.example).
#### Application
```
APP_NAME=Laravel
APP_ENV=local
APP_KEY=
APP_DEBUG=true
APP_URL=http://localhost
```
General application related variables are defined in this block. `APP_KEY` should be defined only once with `php artisan key:generate`, it's used in data encryption and changing it would lead to inability to decode encrypted data.
#### Database
```
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=laravel
DB_USERNAME=root
DB_PASSWORD=
```
Database block. We recommend to use PostgreSQL `DB_CONNECTION=pgsql`. MySQL, SQLite, SQL Server, MariaDB are also supported.

For MySQL or MariaDB, set `explicit_defaults_for_timestamp=ON` in the database server configuration before running the install or update migrations:

```ini
[mysqld]
explicit_defaults_for_timestamp=ON
```

#### Session
```
SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=false
```
`SESSION_SECURE_COOKIE` defaults to `true`, which marks the session cookie as `Secure`, so the browser only sends it back over HTTPS. Local development runs over plain `http://`, where Safari drops such a cookie entirely: every request arrives without a session and the first form submit fails with `419 Page Expired` (CSRF token mismatch). Set it to `false` in your local `.env` — other browsers still accept the cookie today, but nothing guarantees they will keep doing so. Keep it `true` on every HTTPS environment.
#### eHEALTH
```
EHEALTH_API_URL=https://api-preprod.ehealth.gov.ua
EHEALTH_AUTH_HOST=https://auth-preprod.ehealth.gov.ua
EHEALTH_REDIRECT_URI=
EHEALTH_OAUTH_REDIRECT_URI=
EHEALTH_X_CUSTOM_PSK=
EHEALTH_API_KEY=
```
`EHEALTH_API_URL` - URL to the eHealth API environment, `https://api-preprod.ehealth.gov.ua` is URL to the preproduction instance.

`EHEALTH_AUTH_HOST` - URL to the eHealth authentication API

`EHEALTH_REDIRECT_URI` - callback URL registered for the legal entity's connection with eHealth (client/consumer OAuth link). It must be a publicly accessible URL of your application; eHealth redirects to it after the legal entity connection flow.

`EHEALTH_OAUTH_REDIRECT_URI` - URL to the application endpoint, which handles user authentication. It receives authentication code from eHealth, which later is exchanged to the token. Contact eHealth to provide the redirect URL of the application.

`EHEALTH_X_CUSTOM_PSK` and `EHEALTH_API_KEY` - are provided by the eHealth and are used in the authentication process. For more details see eHealth [API documentation](https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/oauth/login).
#### Other
```
CIPHER_API_URL=
```
Application supports qualified digital signatures and uses [Cipher](https://caas.cipher.com.ua) as a service provider. See, Cipher [cryptographic API documentation](https://docs.cipher.com.ua/display/CCSUOS)
## Deployment
```
php artisan first-run
```
This command:
* generates unique application API key (see API_KEY global variable),
* creates tables
* populates tables with data, such as roles and permissions

## What next?

First, start a development server:
```
php artisan serve --host=localhost
```
Successful start of the server will output something like:
```
 INFO  Server running on [http://localhost:8000].  

 Press Ctrl+C to stop the server
```
By default, the application doesn't have any registered legal entities (medical service providers).
To create the first legal entity, register a user with email and password on the registration page. Go to the registration page available at:
```
http://localhost:8000/register
```
The following page should appear:

![screenshot](docs/registration_page.png)

The next step is to fill the form and submit it. After that, on the specified email address, a confirmation email will be sent. Follow the link in the email to confirm the email address.
Note, that the mailer credentials should be configured properly in the `.env` file to enable email sending. E.g., if using [Mailtrap](https://mailtrap.io/) for development, the configuration may look like this:
```
MMAIL_MAILER=smtp
MAIL_HOST=sandbox.smtp.mailtrap.io
MAIL_PORT=2525
MAIL_USERNAME=at4a7769bcbfdf
MAIL_PASSWORD=********ff45
MAIL_ENCRYPTION=null
MAIL_FROM_ADDRESS="hello@example.com"
MAIL_FROM_NAME="${APP_NAME}"
```
Also, for local usage, [Sendria](https://pypi.org/project/sendria/) could be a great option for the mailer.

After following a link specified in the email, the user should be redirected to the login page (and the record in the column `email_verified_at` in the user table should change accordingly). The login page has the following URL:
```
http://localhost:8000/login
```
![screenshot](docs/login_page.png)

To register the first legal entity, check the box "Без авторизації у eHealth" ("Without eHealth authorization").
Then, enter credentials. If all is configured properly, after login, the user should be redirected to the dashboard page with the only option to register a legal entity:

![screenshot](docs/register_legal_entity.png)

There are several steps to register a legal entity, after filling all the data, the last step is to use a Qualified Digital Signature (QDS) to sign the data for eHealth.
Please use the valid QDS certificate of the legal entity or private entrepreneur, otherwise, the application and eHealth will reject the request.
When the registration is successful, which should be visible by the message on the screen, the user should log out. Before moving further, we recommend to configure asynchronous queues for synchronization of data with eHealth.

## Queues
### Command line
To start the queue worker, run the following command:
```
php artisan queue:work --queue=default,sync
```
After code changes, to apply them to the queue worker, restart it with:
```
php artisan queue:restart
```
See more details about queues in the [Laravel documentation](https://laravel.com/docs/13.x/queues#running-the-queue-worker).
### Supervisor
Another approach, which suits production environments better, is to use [Supervisor](http://supervisord.org/). Here is an example configuration file for Supervisor:
```
[program:oh]
process_name=%(program_name)s_%(process_num)02d
command=/opt/homebrew/bin/php /Users/myuser/mis/artisan queue:work --queue=default,sync --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=vitalii
numprocs=8
redirect_stderr=true
stdout_logfile=/Users/myuser/mis/storage/logs/worker.log
stopwaitsecs=3600
```

## Real-time updates

**Broadcasting is optional and disabled by default.** Keep `BROADCAST_CONNECTION=log` from `.env.example` to skip Reverb setup. Notifications are stored in the database and refresh when you open the bell. Without broadcasting, use **Перевірити статус** (Check status) on supported registries. [Queue workers](#queues) still process background synchronization and check asynchronous eHealth submissions.

Composition screens keep their manual refresh controls and never poll from the browser. With Reverb enabled, review and document screens automatically refresh after creation and signing. The patient registry also tracks cancellations and ERLN retries.

For production setup, verification and troubleshooting, see the [Reverb guide](docs/reverb.md).

### Local development

After installing dependencies and creating `.env`, run `php artisan reverb:install` once and accept the prompt to enable Reverb. It generates `REVERB_APP_ID`, `REVERB_APP_KEY` and `REVERB_APP_SECRET` for missing entries. Remove any empty entries for these keys before running the installer.

Keep the generated credentials and check these settings in `.env`:

```dotenv
BROADCAST_CONNECTION=reverb
QUEUE_CONNECTION=database
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080
REVERB_HOST=localhost
REVERB_PORT=8080
REVERB_SCHEME=http
REVERB_ALLOWED_ORIGINS=localhost,127.0.0.1
VITE_REVERB_HOST="${REVERB_HOST}"
VITE_REVERB_PORT="${REVERB_PORT}"
VITE_REVERB_SCHEME="${REVERB_SCHEME}"
```

`BROADCAST_CONNECTION` takes precedence over the legacy `BROADCAST_DRIVER`. After changing `.env`, run `php artisan config:clear` and `php artisan route:clear`. Rebuild with `npm run build` or restart the Vite development server after changing `VITE_REVERB_*`.

Start Reverb and a queue worker in separate terminals alongside the application server:

```bash
php artisan reverb:start --host=127.0.0.1 --port=8080
php artisan queue:work --queue=default,sync
```

If existing workers already listen to `default` and `sync`, restart them to load the new configuration instead of starting another worker. Use `php artisan queue:restart` for Supervisor-managed workers. Restart manually launched workers in their terminals.

For local debugging, add `--debug` to `reverb:start`. To start Reverb automatically, adapt the [Supervisor example](docs/reverb.md#supervise-reverb) to your local PHP binary, project directory and user. Stop the manual process first to free port `8080`.

### Disable broadcasting

Set `BROADCAST_CONNECTION=log`, clear or rebuild Laravel's configuration and route caches, restart the queue workers and reload open tabs. You can then stop the Reverb service.

## Login Methods
After the initial setup and legal entity registration, you can access the application using one of the following methods:

### 1. Standard Login (via eHealth)
This is the official authentication flow used for production-like environments and integration testing.

1. Navigate to the login page: http://localhost:8000/login.
2. Ensure the checkbox "Без авторизації у eHealth" is unchecked.
 ![login_page.png](docs/login_page.png)
3. Select the registered legal entity in the corresponding field.
4. Click the login button. You will be redirected to the eHealth authentication page.
![ehealth_login_page.png](docs/ehealth_login_page.png)
5. Enter your credentials on the eHealth gateway.
6. After successful authentication, you will be redirected back to the dashboard.

### 2. Developer Login (via eHealth)
A specialized entry point for developers that follows the eHealth authentication flow but is optimized for local development and debugging.

![dev_login_page.png](docs/dev_login_page.png)

- URL: http://localhost:8000/dev/login

### 3. Local Login
This method is intended for local development to bypass external eHealth authentication.

![local_login_page.png](docs/local_login_page.png)

1. Navigate to the login page: http://localhost:8000/login.
2. Check the box "Без авторизації у eHealth".
3. Enter your local email and password.

> **Current Status:** This feature is in testing mode and is currently non-functional.
> The development of algorithms for full offline operation (without eHealth connectivity) is still in progress. Please use eHealth-based login methods for now.

After successful authentication, the user is automatically redirected to the application dashboard.

![dashboard_page.png](docs/dashboard_page.png)

> **Note:** For eHealth login to work properly, the `EHEALTH_REDIRECT_URI` in your `.env` must point to a real, accessible URL of your application. For local development, you may set `EHEALTH_CALLBACK_PROD=true` and configure `EHEALTH_URL_DEV` to `http://localhost:8000`.
## Code Style
See [docs/CODE_STYLE.md](docs/CODE_STYLE.md) for the project code style conventions.
