# Meeple

Meeple helps board game groups organize game nights, manage invitations and RSVPs, and keep track of the games they play.

## Features

- Groups, friends, and invitations.
- Game nights with attendance limits, waitlists, reminders, and calendar downloads.
- Game collections and BoardGameGeek integration.
- Play history, scorecards, reusable scorecard designs, and group statistics.
- Profile photos, email privacy controls, and guided onboarding.

## Support and feedback

Meeple is a free, independently maintained project. Bug reports and suggestions are welcome; responses and fixes are provided as time permits. There is no guaranteed response time or ongoing support commitment.

Search [existing issues](https://github.com/searsandrew/meeple/issues) before submitting a bug report or feature request. Issues are public: omit email addresses, passwords, invitation links, access tokens, and other personal information. Signed-in users can send private requests through **Account menu → Report a problem**, including an optional reply email and opt-in import diagnostics. Their request history is visible only to them and support admins.

Report vulnerabilities privately using the process in [SECURITY.md](SECURITY.md).

## Local development

The project uses PHP 8.4, Laravel 13, Livewire 4, Flux 2, and Tailwind CSS 4. You need Composer 2, Node.js 22 with npm, and SQLite (or another supported database).

**Flux Pro is a paid dependency.** You need your own appropriate Flux Pro access to install the application. Its proprietary license is separate from Meeple's MIT license; no Flux Pro source or credentials are included in this repository.

```sh
git clone https://github.com/searsandrew/meeple.git
cd meeple
composer config http-basic.composer.fluxui.dev YOUR_FLUX_EMAIL YOUR_FLUX_LICENSE_KEY
composer setup
```

The authentication command creates an ignored `auth.json`; never commit it. Avoid entering actual credentials in shared terminals or logs. See [Flux installation](https://fluxui.dev/docs/installation) for authentication details.

`composer setup` installs PHP and JavaScript dependencies, creates `.env` if needed, generates an application key, runs migrations, and builds assets. Run it only against your local development configuration. For SQLite, create `database/database.sqlite` first if it does not exist.

Set `APP_NAME=Meeple` in `.env` and configure `APP_URL` for your local server. The default mail transport writes messages, including verification emails, to the application log. Set `BGG_TOKEN` to enable authenticated BoardGameGeek requests. Optional avatar provider settings are listed in `.env.example`.

Start the development environment:

```sh
composer run dev
```

Queued imports and notifications need a queue worker, and timed reminders and waitlist processing need the scheduler. Run these in separate terminals if your development command does not already start them:

```sh
php artisan queue:work
php artisan schedule:work
```

## Checks

```sh
composer ci:check
npm run build
```

CI checks formatting, static analysis, and tests. See [CONTRIBUTING.md](CONTRIBUTING.md) for contribution and CI credential requirements.

## Support administration

Run migrations when deploying this version. To grant an existing verified account admin access, run this command in the target environment:

```sh
php artisan support:admin you@example.com
```

Use `--revoke` to remove access. Grants and revocations are audited; access cannot be granted through registration or profile updates. After granting access, the account menu includes **Admin**.

The admin page opens with an overview of users, verification, recent signups (rolling 7 and 30 days), groups, and future noncanceled game nights. Its user directory provides paginated account details, search, verification and import filters, and links to recovery tools. The private inbox retains New / Resolved / Dismissed states and collection import recovery. A reset invalidates unfinished import jobs and preserves saved games. A retry queues a fresh import using the existing BGG integration; a running queue worker and configured BGG credentials are required. Reasons are required for recovery and status changes, and are stored in the admin-only audit history. Requests are stored in the app; this version does not send support email notifications or provide in-app replies.

For a local walkthrough with sample requests, import states, and audit entries:

```sh
php artisan db:seed --class=SupportDemoSeeder
```

The demo uses four non-admin accounts at `@support-demo.test`, adds five requests and saved sample games, and never queues work or sends email during seeding. It refuses production environments and can be rerun without duplicating records or undoing changes you made while exploring. Start with Maya Chen's stuck-import request: open her recovery tools, reset the import with an internal reason, then mark her request resolved and check Activity. Demo BGG usernames are fictional; retries still use the real configured BGG integration.

Active-user counts use rolling 24-hour, 7-day, and 30-day windows based on each account's last successful signed-in HTML page visit. Automatic polling, background jobs, assets, and failed or redirected requests do not count. The timestamp updates at most once every five minutes without changing the account's profile modification time. It is excluded from user serialization and cannot be set through profile or registration payloads. Tracking begins when this version is deployed; older accounts start with no recorded activity. Run the included migration before serving the updated application.

## Releases and hosting

Meeple is hosted on Laravel Cloud. The proposed production workflow and first-release checklist are in [RELEASING.md](RELEASING.md). Repository files alone do not change Cloud deployment settings.

## License

Meeple's original code is available under the [MIT license](LICENSE). Third-party packages and assets retain their own licenses.
