# WAPM FIDS Community Edition · Roadmap / 路线图

These proposals are open for discussion. Version numbers describe possible targets. No release dates are set.

以下为讨论中的计划，版本号仅表示目标，尚未确定发布日期。

## v0.9.0 · Released / 已发布

[First public release](https://github.com/WAPM-Labs/wapm-fids/releases/tag/v0.9.0) for fresh installations with simulated data. Keep existing RC test sites separate.

首个公开版本仅供全新安装。请使用模拟数据，并保留独立的 RC 测试站点。

## v0.9.1 · Reliability / 可靠性

- Distinguish a cached result from a new update check. Test a timeout followed by a successful retry.
- Show a useful error when GitHub is unavailable without exposing server paths or credentials.
- Test an upgrade from v0.9.0 on an isolated copy. Verify that settings, sample flights and device assignments survive.

- 区分缓存结果和本次检查，测试超时后重试成功的情况。
- GitHub 无法访问时给出具体提示，避免显示服务器路径或凭证。
- 在独立副本中测试从 v0.9.0 升级，核对配置、模拟航班和设备绑定是否保留。

## v0.10.0 · Ideas / 功能提案

Which tasks take the most time during a simulated turnaround? We are considering a preview before publishing display changes and clearer feedback when a gate changes. Describe the steps you use today and what the passenger should see.

一次模拟过站中，哪一步最耗时？目前考虑增加航显发布前预览，并让登机口变更提示更清楚。欢迎分享当前操作步骤以及希望旅客看到的内容。

[Discuss an idea / 参与讨论](https://github.com/WAPM-Labs/wapm-fids/discussions) · [Report a bug / 报告问题](https://github.com/WAPM-Labs/wapm-fids/issues/new/choose)
