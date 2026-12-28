# Contributor notes

Coordinate changes with a maintainer before submitting code. Work on a branch and use an isolated database. Keep changes to the standard source layout. Check language parity and both mobile and desktop presentation.

Run PHP lint on changed PHP files and node --check on changed JavaScript. Test installation, login, role boundaries, device pairing and backups with simulated data when affected. Do not commit generated site data.

The release manifest is a baseline for packaged files. A mismatch after an intentional edit is expected. Review changes and update the release manifest at packaging time. Never suppress a mismatch on a deployed system by overwriting checksums from that installation.

## Licensing

Submit only code you have permission to contribute under AGPL-3.0-only. Identify third-party code and preserve its notices. Record the date and nature of modifications when distributing a modified version.

## Where to start / 参与方式

- [Discussions](https://github.com/WAPM-Labs/wapm-fids/discussions) · Ask for setup help or explore an idea. / 安装求助、交流想法。
- [Issues](https://github.com/WAPM-Labs/wapm-fids/issues/new/choose) · Report a reproducible bug or propose a specific change. / 提交可复现的问题或明确的功能需求。
- [Private security report](https://github.com/WAPM-Labs/wapm-fids/security/advisories/new) · Report vulnerabilities privately. / 私下报告安全漏洞。

Read the [community guidelines](CODE_OF_CONDUCT.md) and [roadmap](ROADMAP.md) before contributing. / 参与前请阅读[社区行为准则](CODE_OF_CONDUCT.md)和[路线图](ROADMAP.md)。
