<p align="center">
  <img src="docs/brand/wapm-fids.svg" width="330" alt="WAPM. FIDS"/>
</p>

<p align="center"><strong>Community Edition</strong> · WAPM Labs</p>
<p align="center">
  <a href="https://github.com/WAPM-Labs/wapm-fids/releases/tag/v0.9.0"><img src="docs/brand/version.svg" alt="v0.9.0"/></a>
  <a href="LICENSE"><img src="docs/brand/license.svg" alt="AGPL-3.0-only"/></a>
  <img src="docs/brand/php.svg" alt="PHP 8.2+"/>
  <a href="https://github.com/WAPM-Labs/wapm-fids/actions/workflows/verify.yml"><img src="docs/brand/checks.svg" alt="CI runs"/></a>
</p>
<p align="center"><a href="README.md">English</a> · <a href="README.zh-CN.md">简体中文</a> · <a href="https://github.com/WAPM-Labs/wapm-fids/releases">Releases</a> · <a href="https://github.com/WAPM-Labs/wapm-fids/issues/new/choose">Issues</a> · <a href="https://github.com/WAPM-Labs/wapm-fids/discussions">Discussions</a> · <a href="ROADMAP.md">Roadmap</a> · <a href="CODE_OF_CONDUCT.md">Community guidelines</a></p>

**Start boarding flight WP218 and watch the status change at gate A12.** WAPM FIDS is a self-hosted flight information display system with English, Chinese and Italian interfaces. Use simulated data on a separate test site, isolated from live operations.

![Westport operations dashboard showing WP218 boarding at A12](docs/screens/overview.png)

## Passenger displays

| Departures · WP218 | Arrivals · WP219 |
| --- | --- |
| [![Departure board](docs/screens/departures.png)](docs/screens/departures.png) | [![Arrival board](docs/screens/arrivals.png)](docs/screens/arrivals.png) |
| **Gate · A12** | **Check-in · B04** |
| [![Boarding groups at A12](docs/screens/gate.png)](docs/screens/gate.png) | [![Check-in service at B04](docs/screens/checkin.png)](docs/screens/checkin.png) |

Select a screenshot to view it full size. The first three displays use the built-in Westport demo. The check-in example adds a simulated counter B04 and flight WP302.

## First run

- **New test site** · Download the Shared ZIP and SHA256SUMS.txt from the same release. [Verify the package](docs/TEST-SHARED.md#english) before installation.
- **Existing sites** · Keep them separate. See [installation limits](docs/UPGRADE.md).
- **Check a live change** · Load the sample airport from System on an empty site. Select simulation data and preview the A12 gate screen in a second tab. Change the boarding status of WP218 in flight management and watch the preview update. To test a separate device, open `/pair` on it.

[Acceptance checklist](docs/ACCEPTANCE.md) · [Release notes](docs/RELEASE.md) · [Private reporting](SECURITY.md) · [Third-party notices](THIRD_PARTY_NOTICES.md)

### Maintainer commands

From a clean source checkout, use Python 3.10+ to run `python3 tools/release.py` for verification or `python3 tools/release.py --build` for the Shared ZIP under dist/. The PHP application itself does not require Python.

For simulated operations only. WAPM FIDS Community Edition is licensed under the GNU Affero General Public License, version 3 only, without warranty. See [LICENSE](LICENSE) and [third-party notices](THIRD_PARTY_NOTICES.md). The separate WAPM PLATFORM is outside the scope of this distribution. See [中文部署说明](README.zh-CN.md). Keep this installation separate from WAPM PLATFORM.

## Deployment


- Fresh shared hosting: use Shared, copy the contents of htdocs once, including both .htaccess files, and verify that /_private/check.txt returns HTTP 403 before setup. Private paths below are under _private on shared hosts.
- Standard source installation: expose only public/ through Apache with mod_rewrite and .htaccess overrides enabled. Never publish the project root.

Use HTTPS, PHP 8.2+ (tested locally on 8.4), sessions, PDO MySQL, DOM, mbstring, GD and OpenSSL. Disable display_errors, grant PHP write access to config and storage and provision an empty dedicated MariaDB database with InnoDB.

1. Visit /setup?lang=en. Read the one-time key after // in config/install-key.php using the host file manager. Enter database details and the first administrator credentials. If installation fails, inspect the logs and partial tables before retrying with an empty database.
2. Sign in, verify setup is closed and check System. On an empty site load the sample airport or configure resources, flights and screens. Open /pair on a separate display and enter the pairing code. Verify updates, languages and device pause.
3. System compares 43 distributed files with release.json. Changes to line endings also count. Runtime data, config, the manifest and the private directory access rule are outside this check. Use binary transfers. This check does not authenticate the publisher.

## Recovery

Enable backups under System to create ce_snapshots. Each slot holds one snapshot up to 6 MiB. Keep downloaded .wfb files and the original config.php separately. The original key is required. Accounts, device credentials and logs remain in place. Maintain full file and database backups separately. Uploading stages a file only. Before restoring, pause edits, verify the timestamp and counts, save a current copy and confirm with the administrator password. Check flights and device assignments afterwards. Only the most recent pre-restore copy is retained.

## Before distribution

Retain public/assets/QR-LICENSE.txt and public/assets/OFL-Manrope.txt. Review provenance, licensing and security before public release. Exclude real configuration, logs, database dumps, setup keys and device credentials.

## Maintainer resources

[Release checklist](docs/RELEASE-PAGE.md) · [Draft brand guidelines](docs/BRAND.md)

Pushes and pull requests verify the packages and test a fresh installation with MariaDB. Run FIDS build manually to verify and upload a test ZIP. Pushing a matching version tag triggers FIDS release, which publishes both ZIPs and checksums to GitHub. Server installation is manual. Review release.json before tagging.
