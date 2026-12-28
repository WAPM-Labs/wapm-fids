# Release checklist · 发布检查清单

For 0.9.0 skip predecessor and upgrade checks. Verify the Shared archive.

0.9.0 无前序公开版本，跳过升级相关检查，校验 Shared 包。

## English

- [ ] Follow the [build instructions](RELEASE.md). Confirm the version, previous tag and upgrade base. Run `python tools/test_package.py`.
- [ ] Check the final commit's installation and login tests. Verify the [host access rules](TEST-SHARED.md) separately.
- [ ] Test the [upgrade](UPGRADE.md) on an isolated copy with simulated data. Verify settings and device bindings.
- [ ] Before making the repository public, review history, screenshots, contributor contact details and [third-party sources](../THIRD_PARTY_NOTICES.md).
- [ ] Confirm the release tag points to the reviewed commit. Mark candidates as pre-releases. Verify the downloaded Shared and Upgrade archives against SHA256SUMS.txt.

## 中文

- [ ] 按[构建说明](RELEASE.md)核对版本、上一版标签和升级基准，运行 `python tools/test_package.py`。
- [ ] 确认最终提交通过全新安装和登录测试，另行验证[主机访问控制](TEST-SHARED.md)。
- [ ] 在使用模拟数据的独立副本上[测试升级](UPGRADE.md)，核对设置和设备绑定。
- [ ] 公开仓库前检查提交历史、截图、贡献者联系方式和[第三方代码与资源来源](../THIRD_PARTY_NOTICES.md)。
- [ ] 确认标签指向已审核的提交，将候选版标为预发布版。下载 Shared 和 Upgrade 两个压缩包，对照 SHA256SUMS.txt 校验。
