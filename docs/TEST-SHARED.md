# Shared ZIP · 0.9.0

## 中文

1. 在 Releases 的同一版本下载 Shared ZIP 和 SHA256SUMS.txt。在下载目录运行下方 PowerShell 命令。仅在显示 OK 后解压。不要用 Actions 外层压缩包的摘要比较。
2. 准备独立 HTTPS 测试站和空数据库，按[环境要求](../README.zh-CN.md)配置。将 htdocs 内的内容上传到测试站根目录，保留两份 .htaccess。
3. 配置数据库前先在浏览器检查 /_private/check.txt 的 HTTP 状态。必须为 403。若为 200、404 或重定向，停止安装并检查目录与访问控制。
4. 打开 /setup?lang=zh，在主机文件管理器读取 _private/config/install-key.php 中的安装码，按页面提示安装。不要分享安装码。
5. 在系统页检查 43 项文件校验，导入模拟机场，第二台设备打开 /pair。修改模拟航班登机状态，核实配对屏更新。记录版本、浏览器、结果和脱敏后的错误。
6. 如需回退，先停用测试站，保留诊断记录，恢复同一时间点的文件和数据库。不要连接生产数据库。

## English

1. Download the Shared ZIP and SHA256SUMS.txt from the same release. Run the PowerShell check below in the download directory. Extract only after OK. The outer Actions artifact has a different digest.
2. Follow the [requirements](../README.md) on an isolated HTTPS site with an empty database. Copy the contents of htdocs including both .htaccess files.
3. Before setup verify HTTP 403 for /_private/check.txt. Stop on any other response and review paths and access controls.
4. Visit /setup?lang=en. Read the one-time key from _private/config/install-key.php in the hosting file manager. Keep it private.
5. Check all 43 file entries in System. Load the sample airport and pair a second browser at /pair. Change a simulated boarding status and confirm the paired display updates. Record version, browser, outcome and redacted errors.
6. For rollback take the test site offline, retain diagnostics and restore matching file and database snapshots. Keep production databases disconnected.

## PowerShell

```powershell
$file = 'WAPM-FIDS-CE-v0.9.0-Shared.zip'
$pattern = '^([0-9a-fA-F]{64}) +'+[regex]::Escape($file)+'$'
$lines = @(Get-Content -LiteralPath SHA256SUMS.txt -ErrorAction Stop | Where-Object { $_ -cmatch $pattern })
if ($lines.Count -ne 1 -or $lines[0] -cnotmatch $pattern) { throw 'Expected one checksum for this ZIP' }
$expected = $Matches[1]
if ((Get-FileHash -LiteralPath $file -Algorithm SHA256 -ErrorAction Stop).Hash -ne $expected) { throw 'Checksum mismatch' }
'OK'
```
