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
<p align="center"><a href="README.md">English</a> · <a href="README.zh-CN.md">简体中文</a> · <a href="https://github.com/WAPM-Labs/wapm-fids/releases">Releases</a> · <a href="https://github.com/WAPM-Labs/wapm-fids/issues/new/choose">Issues</a> · <a href="https://github.com/WAPM-Labs/wapm-fids/discussions">讨论区</a> · <a href="ROADMAP.md">路线图</a> · <a href="CODE_OF_CONDUCT.md">社区行为准则</a></p>

**在后台为模拟航班 WP218 开放登机，查看 A12 登机口屏上的状态变化。** WAPM FIDS 是一套自托管航显系统，支持中文、英语和意大利语。请在独立测试站使用模拟数据，与真实运行系统隔离。

![西港机场运行概览，WP218 正在 A12 登机](docs/screens/overview-zh.png)

## 旅客看到的屏幕

| 出发航班 · WP218 | 到达航班 · WP219 |
| --- | --- |
| [![出发屏](docs/screens/departures.png)](docs/screens/departures.png) | [![到达屏](docs/screens/arrivals.png)](docs/screens/arrivals.png) |
| **登机口 · A12** | **值机柜台 · B04** |
| [![登机口分组状态](docs/screens/gate.png)](docs/screens/gate.png) | [![值机柜台服务舱位](docs/screens/checkin.png)](docs/screens/checkin.png) |

点击图片查看原图。前三块屏幕使用内置西港机场演示数据。值机屏额外配置了模拟柜台 B04 和航班 WP302。

## 第一次运行

- **新建测试站** · 下载同一版本的 Shared ZIP 和 SHA256SUMS.txt，按[安装验收指南](docs/TEST-SHARED.md#中文)核对文件。
- **已有站点** · 请保留原站，参阅[安装限制](docs/UPGRADE.md)。
- **验证联动** · 在空站的「系统」页导入演示数据，切换到「模拟数据」。在「显示屏管理」预览 A12 登机口屏，再到「航班管理」修改 WP218 的登机状态，观察预览变化。测试另一台设备时打开 `/pair` 完成配对。

[验收清单](docs/ACCEPTANCE.md) · [发布说明](docs/RELEASE.md) · [安全报告](SECURITY.md) · [第三方声明](THIRD_PARTY_NOTICES.md)

### 维护者命令

在干净的源码根目录使用 Python 3.10 或更高版本执行 `python3 tools/release.py` 校验文件。执行 `python3 tools/release.py --build` 在 dist/ 生成共享主机安装包。网站运行无需 Python。

仅供模拟测试。社区版采用 GNU Affero 通用公共许可证，仅限第 3 版，不提供担保。详见 [LICENSE](LICENSE) 和[第三方声明](THIRD_PARTY_NOTICES.md)。本次授权范围不包括独立的 WAPM PLATFORM。请使用独立测试站点，不与 WAPM PLATFORM 共用数据库。请勿用于真实机场运行。

## 选择安装方式


- 新建共享主机站点使用 Shared。将 htdocs 内容放到该域名唯一的 htdocs 中，保留根目录及 _private 下的 .htaccess。确认 /_private/check.txt 返回 403，再进入安装页。若能看到文件内容，立即停止并修正访问控制。
- 标准源码部署仅公开 public/。其余目录放在同级，禁止把仓库根目录作为网站根目录。使用 Apache、mod_rewrite 和允许 .htaccess 生效的配置。

## 全新安装

1. 使用 HTTPS、PHP 8.2 及以上（本地测试 8.4）、Session、PDO MySQL、DOM、mbstring、GD 和 OpenSSL。关闭 display_errors。准备独立空 MariaDB 数据库，表引擎为 InnoDB。允许 PHP 写入 config 与 storage。共享版这两个目录位于 _private 下。
2. 打开 /setup?lang=zh。在主机文件管理器中查看 config/install-key.php，复制双斜线后的安装码。输入数据库连接信息和首位管理员信息。不要提交实际密钥。安装中断时先核对日志和已创建的表，勿清空已有业务库。
3. 登录后确认 /setup 已关闭，检查「系统」的发布文件校验。空站可以导入模拟机场，也可以自行配置机场、航班、显示屏。在新设备上打开 /pair，使用后台生成的配对码。检查三种语言、航班更新和设备暂停功能。
4. 文件校验对照 release.json，覆盖 43 个应用、语言、SQL 和前端文件。配置、上传内容、清单本身及 _private/.htaccess 不参与。换行转换也会产生差异，建议使用二进制传输。清单不提供独立的发布者身份认证。

## 备份与恢复

在「系统」启用备份会创建 ce_snapshots 表。每类一份，最多 6 MiB。下载 .wfb 后分开保存原 config.php，恢复依赖原密钥。账号、设备绑定和审计记录不随业务备份回退。定期另存完整数据库及站点文件。上传只做校验和暂存。正式恢复前停止编辑，核对时间与统计，保存当前副本，展开恢复选项并确认。恢复后检查航班、屏幕和设备。仅保留最近一次恢复前副本。

## 发布前

检查公开目录、日志和备份，保留 public/assets/QR-LICENSE.txt 和 public/assets/OFL-Manrope.txt。二维码脚本与字体的核验记录见[第三方声明](THIRD_PARTY_NOTICES.md)。完整安全审查尚未完成。不要公开配置、数据库导出、安装码、设备凭证或真实机场数据。

## 维护者资源

[发布检查清单](docs/RELEASE-PAGE.md) · [品牌使用指南草案](docs/BRAND.md)

代码推送和拉取请求会验证安装包并在临时 MariaDB 环境中测试全新安装。手动运行 FIDS build 可验证并上传测试包。推送匹配的版本标签会触发 FIDS release，将安装包和校验文件发布到 GitHub。服务器需手动部署。打标签前请核对 release.json。
