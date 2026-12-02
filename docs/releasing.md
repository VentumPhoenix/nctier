<!--
  SPDX-FileCopyrightText: 2026 VentumPhoenix
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Releasing

## A release

1. In `CHANGELOG.md`, move the notes under `## Unreleased` into a section
   `## <version> — <date>` with a short introduction. Set `<version>` in
   `appinfo/info.xml`, and the install links in `README.md` and
   `docs/admin-guide.md`.
2. Commit, tag `v<version>` and push the tag.

`.github/workflows/release.yml` then runs the whole test suite, validates
`appinfo/info.xml` against the App Store schema, builds the archive with
`dev/build-release.sh` and publishes a GitHub release: the notes of that
section, the archive and its SHA-256. A version with a suffix, such as
`0.1.0-beta.6`, becomes a pre-release. Then the release goes to the App
Store (below).

Instead of pushing the tag, you can create the release in GitHub's web
interface with a new tag `v<version>`; step 1 is needed all the same, as the
workflow stops if the tag and `appinfo/info.xml` differ. The release is
visible at once then, and gets the archive once the tests passed. Without
notes of its own, it gets those of `CHANGELOG.md`.

## The Nextcloud App Store

### Once: certificate and registration

1. `dev/appstore.sh request` creates the key and the certificate request in
   `~/.nextcloud/certificates/`, as the App Store documentation has it. The
   key is secret: whoever has it can publish releases of nctier. Keep a copy
   somewhere safe; a lost key means a new certificate.
2. Request the certificate with a pull request to
   [nextcloud/app-certificate-requests](https://github.com/nextcloud/app-certificate-requests)
   that adds `nctier/nctier.csr`. The maintainer signs off the commit
   (`git commit -s`), fills in the template of the pull request, and
   declares AI assistance as
   [Nextcloud's AI policy](https://github.com/nextcloud/.github/blob/master/AI_POLICY.md)
   asks. Nextcloud answers with the certificate; save it as
   `~/.nextcloud/certificates/nctier.crt`.
3. `dev/appstore.sh register` checks that the certificate belongs to the key
   and writes the certificate and the signature that
   <https://apps.nextcloud.com/developer/apps/new> asks for into a file each,
   next to the key: the whole content of each file goes into its field.

### Each release

- **Automatically:** with the repository secrets `APP_PRIVATE_KEY` (the key)
  and `APPSTORE_TOKEN` (the API token of the App Store account,
  <https://apps.nextcloud.com/account/token>), `.github/workflows/appstore.yml`
  uploads every release to the App Store once it is published on GitHub: it
  signs the archive attached to the release. *App Store* → *Run workflow* in
  the Actions tab uploads any published version, for example again after an
  error. Setting the secrets, in Git Bash:

  ```bash
  tr -d '\r' < ~/.nextcloud/certificates/nctier.key | gh secret set APP_PRIVATE_KEY --repo VentumPhoenix/nctier
  gh secret set APPSTORE_TOKEN --repo VentumPhoenix/nctier
  ```
- **By hand:** `dev/appstore.sh release <version>` checks the published
  archive against its SHA-256 and writes the download link and the signature
  that <https://apps.nextcloud.com/developer/apps/releases/new> asks for into a
  file each. With `APPSTORE_TOKEN` set, it uploads the release itself.

### What the App Store makes of it

- **Pre-releases** are offered only to servers that ask for them:
  `occ app:install nctier --allow-unstable` and
  `occ app:update nctier --allow-unstable`, the update channel *beta*, or
  `'appstore.experimental.enabled' => true` in `config.php`.
- **Release notes** come from `CHANGELOG.md` in the archive: for a
  pre-release the section `## [Unreleased]`, for a release the section
  `## <version>`. `dev/build-release.sh` puts the notes of a pre-release
  under `## [Unreleased]` in the archive, and stops if the App Store would
  show other notes than the release's. Before the first release without a
  suffix, 0.1.0: the App Store also counts every section
  `## 0.1.0-beta.<n>` as part of 0.1.0, so the archive of 0.1.0 must leave
  them out or name them differently. The build stops until then.
- **Code signing** (`appinfo/signature.json`, `occ integrity:sign-app`) is
  not used. Nextcloud checks an app it does not ship only if the app brings
  that file, and once one release is signed, every later one must be too.
  Featured apps must be signed.
