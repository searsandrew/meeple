# Contributing

Bug reports, suggestions, and focused pull requests are welcome. This is a free project maintained as time permits; submissions do not guarantee a response, acceptance, or a fix.

## Reporting problems

Search existing issues first, then use the bug or feature request template. Include reproduction steps and the version or commit if known. Remove personal information and credentials from screenshots and logs. Follow [SECURITY.md](SECURITY.md) for vulnerabilities.

## Changes

Follow the [README setup instructions](README.md). Start a topic branch from `develop` once that branch exists; until then, use `main`. Open pull requests against the same integration branch. Discuss larger changes in an issue before investing substantial work.

Follow surrounding code conventions, keep changes focused, and add regression tests for behavior changes. Run `composer ci:check` and `npm run build` before submitting. Never commit `.env`, `auth.json`, user data, or proprietary dependency source.

## CI and private dependencies

Trusted CI runs require repository Actions secrets named `FLUX_USERNAME` (Flux account email) and `FLUX_LICENSE_KEY` (Flux license key). They must be repository secrets, not merely environment secrets: the CI job does not select an environment.

The workflow configures Composer authentication before installing packages. GitHub does not normally expose repository secrets to fork pull requests or Dependabot runs. The credential-dependent job skips these runs; a skip is not a passing test result. Maintainers must review the change and run the checks in a trusted context before merging. Do not use `pull_request_target` to run contributed code with repository secrets.

The Composer Dependabot updater is configured with a private registry scoped to `composer.fluxui.dev`. Add `FLUX_USERNAME` and `FLUX_LICENSE_KEY` in GitHub's separate Dependabot secret store as well; Actions secrets do not configure that access. Without these Dependabot secrets, Composer dependency update checks cannot authenticate.

Contributions to Meeple are made under the MIT license. Third-party dependencies retain their own licenses.
