# WAPM FIDS CE v0.9.0-rc.1 · Private prerelease draft

Audience: invited evaluators using simulated data. Keep the repository and release private. The Community Edition is licensed under [AGPL-3.0-only](../LICENSE). Keep the corresponding source with the installation package.

## Changes

- The administrator's System page checks 40 distribution files against the matching release manifest.
- Backup completion notices are displayed once after the operation.
- Chinese and English setup guides cover both deployment layouts.

## Which files to use

For a fresh shared site, extract the full Shared package once. Existing 0.8.1 Beta shared installations can use Shared-Patch after a full backup. Standard servers must expose only public/. Do not mix the manifests for the two layouts.

## Acceptance and limits

Local checks covered clean installation in both layouts, a shared 0.8.1 upgrade, roles, pairing, CSV export and backup rollback. Local routing used a test router. Verify Apache access control separately. The shared test site reported 40/40 after replacing two historical SQL files. Do not execute those files to repair a file mismatch. Detailed checks in [the acceptance checklist](ACCEPTANCE.md).

Keep original configuration keys separately. Business backups have a 6 MiB limit. Stable GitHub release information may be unavailable during private testing. The manifest is not a digital signature. No production certification or independent security audit is claimed.
