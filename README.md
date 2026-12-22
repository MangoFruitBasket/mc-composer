# Mailchimp Composer

WordPress plugin for writing newsletters and sending them through Mailchimp or Laposta.

## Releasing a version

1. Change the plugin in `mc-composer/`.
2. Raise the version in `mc-composer/mc-composer.php`, in the header and in `MCC_VERSION`.
3. Add a `## <version>` section with the changes to `CHANGELOG.md`.
4. Push to `main`. The Release workflow builds the zip and publishes it.

WordPress sites check twice a day. Dashboard → Updates → Check again does it at once.
