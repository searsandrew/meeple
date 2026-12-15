# Releases and production deployment

The release workflow is implemented in `.github/workflows/release.yml`. Complete the Cloud and GitHub environment setup below before publishing the first release.

## Branches

- `develop`: integration branch for ongoing work.
- Topic branches such as `codex/repository-release-setup`: focused changes merged into `develop`.
- `main`: reviewed release candidates, with required CI checks before merging.
- Version tags such as `v1.0.0`: the exact commits published as GitHub releases.

Keep Cloud production connected to `main`, but disable push-to-deploy before merging work that should not immediately go live. Merely creating `develop` does not stop automatic production deployments.

After these setup changes are reviewed and merged, create `develop` from the updated `main`, push it, and switch local work to it. Subsequent feature branches should start from `develop`. Merge a tested release candidate into `main` before tagging it.

## One-time repository setup

- Add repository Actions secrets `FLUX_USERNAME` and `FLUX_LICENSE_KEY`. Add the same names in the separate Dependabot secret store for its private Composer registry.
- Push the CI fix and confirm a fresh workflow run passes. Re-running an old failed run uses its old workflow and will not pick up the fix.
- Enable Issues and private vulnerability reporting in GitHub settings.
- Configure notifications for private reports and issues.
- Protect `main` and `develop` with pull requests and required checks. Do not treat skipped credential-dependent checks as successful validation of outside contributions.
- Review tracked files and Git history for exposed secrets. If any were exposed, rotate them; deleting a file alone does not revoke credentials. A complete history scan has not yet been performed.
- Confirm dependency licenses and contributor setup requirements, particularly Flux Pro.

## One-time Laravel Cloud setup

Confirm the production application and environment first. In that environment's Settings > Deployments:

1. Keep the source branch set to `main`.
2. Disable **Push to deploy**.
3. Enable a **Deploy hook**. Treat its URL as a secret.
4. Add the URL to GitHub as `LARAVEL_CLOUD_DEPLOY_HOOK` in a protected `production` environment. Restrict deployment to approved release tags and use a required reviewer if desired.
5. Confirm Cloud has its own Flux Composer credentials, production mail configuration, queue processing, scheduler, and persistent storage. GitHub Actions secrets do not configure Cloud builds.

The included GitHub Actions release workflow:

- Triggers on `release: published`, with a manual recovery option for existing published stable releases. Pushes and draft releases do not deploy.
- Skips prereleases and requires a stable version tag such as `v1.0.0`.
- Resolves the tag to its exact commit, including annotated tags, and verifies that commit belongs to `main`.
- Calls the reusable tests workflow against that exact SHA, including formatting, static analysis, tests, and the setup asset build.
- Uses the `production` environment and serializes release runs without canceling a running deployment request. Configure protection rules in GitHub. GitHub concurrency can replace a pending run when multiple releases are published rapidly; publish one release at a time.
- Uses `curl` with an `Accept: application/json` header to POST to the Cloud deploy hook with `commit_hash` set to that exact SHA, preserving other hook query parameters. Cloud requires the commit to belong to its configured branch.
- Fails on HTTP errors, rejects redirects, avoids printing the hook URL, and does not automatically retry deployment requests.
- Reports "deployment requested" in its summary. The hook does not monitor deployment completion: check Cloud until completion and verify production before calling the release deployed.

Create the `production` environment under GitHub repository Settings > Environments. Add its environment secret `LARAVEL_CLOUD_DEPLOY_HOOK`, using the full deploy hook URL from the intended Cloud production environment. Keep `FLUX_USERNAME` and `FLUX_LICENSE_KEY` as repository Actions secrets so the preceding checks job can use them. Configure allowed deployment tags as `v*`; optionally add a required reviewer.

Merge this workflow into `main` before creating the release tag, so the released commit includes it. Drafts, prereleases, ordinary pushes, and PR merges do not deploy. To retry using the same workflow revision, use Actions > Release to Laravel Cloud > the run > Re-run failed jobs. After a workflow fix is merged, use Actions > Release to Laravel Cloud > Run workflow, select branch `main`, and enter the existing release tag (for example `v1.0.0`). This runs the updated workflow while testing and deploying the original tagged commit; it requires an existing published stable release. If your production environment permits only tags, also allow branch `main` for manual recovery runs. First check Cloud to avoid duplicating a request that was accepted before a connection timeout.

References: [Cloud deployments](https://laravel.com/cloud/docs/deployments), [GitHub release management](https://docs.github.com/en/repositories/releasing-projects-on-github/managing-releases-in-a-repository).

## First release: v1.0.0

1. Complete the repository and Cloud setup above, including merging the release deployment workflow.
2. Merge reviewed changes into `main` and confirm checks pass for the intended commit. Confirm the production deployment configuration has no unintended staged changes.
3. Open GitHub > Releases > Draft a new release. Create the tag `v1.0.0` against the intended commit on `main`.
4. Title it **Meeple 1.0 — Initial public release**. Summarize features, limitations, and support expectations; do not include private information.
5. Save and review the draft. Leave prerelease unchecked for a stable release.
6. Publish. Approve the production deployment if configured, monitor it to completion, and verify sign-in, group access, game nights, email, and queued work using test data.
7. Create or update `develop` from the released `main` and return local development to it.

GitHub automatically provides source archives. Do not upload `.env`, `auth.json`, user data, or vendor dependencies as release assets.

Suggested initial release notes:

> Meeple's first stable release helps board game groups coordinate game nights and track their games.
>
> Features include groups and invitations, RSVPs and waitlists, reminders and calendar downloads, game collections with BoardGameGeek integration, play history, scorecards, and group statistics.
>
> Meeple is free and independently maintained. Report bugs and suggestions through GitHub Issues; responses and fixes are provided as time permits. Issues are public, so omit personal information. Follow SECURITY.md for private vulnerability reports.
>
> Self-hosting requires suitable Flux Pro access. Third-party services require their own configuration.

## Later releases

Use `v1.0.1` for fixes, `v1.1.0` for compatible features, and `v2.0.0` for breaking changes. Write release notes describing user-visible changes and migration requirements. Keep published tags fixed; publish a new version for a correction.

Before production changes, confirm database backup and recovery options. A Cloud application rollback does not reverse database migrations or restore user data. For a failed deployment, inspect Cloud's logs and follow its documented recovery process rather than moving an existing release tag.
