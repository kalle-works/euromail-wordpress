# Euromail – SMTP & Email API

WordPress plugin that routes `wp_mail()` through the [euromail.dev](https://euromail.dev) transactional email API, with an SMTP fallback and a delivery log.

## Publishing releases

A successful push CI run on `main` starts [Release](https://github.com/kalle-works/euromail-wordpress/actions/workflows/release.yml). Semantic Release creates a version for release-worthy commits. The package job verifies the install, activation, mock send and log before uploading the ZIP to GitHub. The WordPress.org job checks the latest release digest and tagged files, then publishes the same ZIP contents and matching screenshots to [SVN](https://plugins.svn.wordpress.org/euromail-smtp-email-api/).

Set `SVN_USERNAME` and `SVN_PASSWORD` in GitHub Actions repository secrets. Use the committer’s dedicated WordPress.org SVN password. Missing credentials fail the publish step.

### Retrying a published GitHub ZIP

In Actions, choose Release → Run workflow on `main`. Enter the latest version without the `v` prefix. Leave the dry run enabled to inspect the proposed SVN changes. Run again with dry run disabled to commit. This does not rebuild the ZIP or bump the version. An existing SVN tag is never replaced.

Verify the [directory listing](https://wordpress.org/plugins/euromail-smtp-email-api/) and download after deployment. If WordPress.org requests release confirmation, a committer must confirm the pending release there.
