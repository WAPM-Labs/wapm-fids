# 0.9.0

First public release for simulated airports. [Fresh installation only](TEST-SHARED.md). No upgrade package.
首个公开版本，仅供模拟机场使用。[请全新安装](TEST-SHARED.md)，本版不提供升级包。

## Maintainers

For 0.9.0 keep tools/upgrade-base.json set to null. For subsequent releases update the upgrade guide and use the following procedure.

From the repository root, pin a trusted previous Shared archive with
`python tools/upgrade.py PATH_TO_SHARED EXPECTED_SHA256` using the previous release checksum.
Review and commit tools/upgrade-base.json. The build compares its version with the previous first-parent version tag.
Set release.json version, run `python tools/sync_version.py`, update the guides and release summary, and run `python tools/test_package.py`.
Automatic overlays reject removals, database file changes and unreviewed paths. Review application compatibility separately.
The PHP loopback test does not enforce Apache rules. Check HTTP 403 for /_private/check.txt on the target host.

后台支持仅稳定版或包含预发布版。查询最近最多 100 条可访问的发布记录，不发送 GitHub 凭据。私有仓库请登录 GitHub 查看。

The system page checks up to 100 accessible releases without credentials. Choose stable only or include pre-releases. For private repositories open GitHub while signed in.
