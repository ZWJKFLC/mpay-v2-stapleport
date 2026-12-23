# Stapleport Collect for MPAY V2

适配 [MPAY V2 Webman 支付插件接口](https://github.com/techhaha/mpay_v2/tree/884a06193d0059288437cba788f169d1ceb747fe) 的第三方插件。使用独立支付方式 `sp_collect`，通道配置只需自己控制的 EVM 收款地址。不要填写私钥、助记词或交易所充值地址。[MPAY V1 插件](https://github.com/ZWJKFLC/mpay-stapleport) 使用不同的接口，请按宿主版本安装。

| 功能 | 测试模式 | 正式模式 |
|---|---|---|
| 人民币计价、自动折算、锁定报价 | USDSP | USDT |
| 钱包连接、切换网络、转账 | Stapleport Testnet 78756 | BNB Smart Chain 56 |
| 地址二维码、复制、倒计时、自动验款、区块浏览器 | 支持 | 支持 |
| 领取测试币、免钱包自动付款 | 支持，自动付款限 100 USDSP 以下 | 关闭 |
| MPAY 后台补查 | 模拟到账仍待付 | 服务端验款通过才返回成功 |
| 扫描器提交成功回调 | 永不提交 | 仅提交已核验的实付记录 |

测试到账只显示在收银页，MPAY 单按原规则到期。正式发货由商户系统收到 MPAY 的有效通知后幂等处理。插件不支持退款、主动关单或转账。

## 0.1.2 升级和预检

请替换新版 `public/stapleport/checkout.html`，清理缓存并刷新旧标签页。收银台会在请求发送前复核订单、账号和网络。明确拒绝后重新查单。钱包超时、结果不明或已返回交易哈希时，请先查交易和原单，切勿清除浏览器记录重付。同一浏览器、配置和站点的标签页共享付款保护。请只用一个设备、一个页面操作。浏览器需允许本地存储，并支持 Web Locks 或 IndexedDB 才能通过按钮发款。

截止时按原单再查款。查询失败保留原状态供重查。确认无款才记过期，有到账迹象的过期单转 `review`，不会按成功入账。核对时在私有库 `sp_orders` 按支付单号 `txn` 查 `ref`、`checked` 和 `state`，再比对宿主流水与原网络到账，记录处理人及处理结果。过期后新收到的迟款需人工对账。请勿公开 `secret` 和完整记录。

1. 先在隔离站升级，暂停新开 Stapleport 订单，备份插件和整个私有目录。保留原配置、SQLite、订单记录和其他支付渠道。把新版 `app/`、`public/` 中的 Stapleport 文件和根目录两个 `stapleport-*.php` 一起更新，刷新插件目录并重载相关进程。
2. 收银页使用 MPAY 的 Composer 依赖与原有 MySQL 配置，只读核对商户订单、当前支付单和渠道。确认 PHP-FPM 可加载相同的环境配置、`config/database.php` 和 PDO MySQL，数据库时间按宿主默认的上海时区处理。无需另填密码。
3. 在 MPAY 根目录用收银服务用户运行 `php stapleport-preflight.php`。核对输出的网络和 `preflight OK`。此命令不创建订单或转账。失败时先核对 PHP 扩展、目录权限、环境配置和未结订单。切网前需处理原网络未结单，误切后请恢复原模式并对账。测试站和正式站分开部署。
4. 测试模式下新建一个订单，确认能看到二维码。在宿主中关闭订单或换用其他渠道，旧页应在下次核对后隐藏地址并拒绝付款。再用新订单验证测试币到账不发货，确认其他渠道仍按原流程工作。无法核验时切勿继续付款。
5. 更换收款钱包只影响新订单，旧单按原地址核验。任一路检测到入账后都不会重新开放付款。部分到账、迟到或收款状态冲突请人工核对，切勿按原金额重付。已复制或截图的链上地址无法撤销。

本版用上游原表结构在隔离的 MariaDB 验证预检、有效支付单和换单拦截。收款与通知使用本地模拟，历史测试链记录见下文。未做主网实付。

## 安装到隔离测试站

1. 使用单机部署和独立 HTTPS 域名。准备 MPAY V2 原有依赖、64 位 PHP 8.2+、cURL、PDO SQLite 和 mbstring。Webman、PHP-FPM 和 CLI 需能读写同一个私有目录，建议用同一服务用户执行，保持系统时间同步。保留完整的宿主插件目录并备份数据库。合并本包的 `app/`、`public/` 至 MPAY 根目录对应层级，再复制 `stapleport-scan.php`、`stapleport-preflight.php` 和 `settings.example.php` 至根目录。遇到同名文件先检查差异。
2. 在 MPAY 根目录首次创建私有配置。编辑 `stapleport-private/settings.php`，将 `origin` 改成与 MPAY 的 `site_url` 一致的 HTTPS 根地址，末尾无斜杠。保留 `mode` 为 `test`。

```sh
umask 077
mkdir stapleport-private
cp -n settings.example.php stapleport-private/settings.php
touch stapleport-private/test.sqlite
```

3. 保留原有 Webman 反向代理和 API 路由。收银台另用 PHP-FPM。在 Nginx 的站点配置中加入以下规则，替换绝对目录和套接字。保留原始 REQUEST_URI，禁用缓存，禁止直连 Webman 端口。私有目录、脚本源码、配置和日志均不可公开访问。避免在代理、监控和应用日志中记录完整收银链接或回调头。

```nginx
location ^~ /stapleport/ {
    access_log off;
    if ($uri !~ "^/stapleport/(checkout|status)/[a-f0-9]{48}/$") { return 404; }
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /srv/mpay/public/stapleport/index.php;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}
```

4. 按宿主流程重启常驻进程。在管理后台新增并启用支付方式 `sp_collect`，标明“SP 测试币，仅演示”。确认其他插件文件齐全后刷新支付插件目录。当前宿主同步时会删除已经找不到源文件的插件定义。启用 Stapleport Collect，新增插件配置并填写收款地址，关联测试支付通道和路由。不要关联生产商户。
5. 每分钟用同一服务用户执行一次 `php /srv/mpay/stapleport-scan.php`，替换为实际路径。监控退出码和积压，每轮最多 100 单。用测试商户下人民币订单，跳转收银页后选择免钱包测试付款或钱包转账。核对区块浏览器和收银页，再在 MPAY 后台补查，确认支付单保持待付。不要重复转账。

## 正式模式与对账

另建独立环境，设置 `mode` 为 `bsc`，预建权限受限的 `stapleport-private/bsc.sqlite`。支付方式注明“USDT · BSC BEP20”。先验证商户通知、对账、权限、备份恢复和故障处理。未完成订单存续期间不要切换模式、钱包或通道。不要公开数据库、临时付款链接或请求日志。

MPAY 传入人民币分。插件使用 [Frankfurter 的 ECB 参考汇率](https://frankfurter.dev/) 折算美元，向上取到美分，按美元与支付币 1:1 锁定报价。二维码只含订单地址。正式模式只接受 [BSC 上的 USDT](https://bscscan.com/token/0x55d398326f99059ff775485246999027b3197955)，付款人需预留 BNB。订单地址到账和[归集到收款钱包](https://collect.stapleport.com/developers/guides/sweep-costs/)是两个步骤，启用前核实归集成本和最低可用金额。

同一支付号重试时复用原报价与地址。服务器同时核对 Collect 订单、链上已最终确认区块、创建时到账基线和增量。按 MPAY 与 Collect 中更早的期限执行，预留扫描和确认时间。超额、收款异常、到期后才验到的款项、商户取消或持续回调失败需人工对账。不要根据前端展示、回跳、交易哈希或请求金额发货。

买家关闭页面后仍可通过扫描器或 MPAY 后台补查验款。正式扫描器向本站 `/api/pay/{支付号}/callback` 发送短时签名头 `X-Stapleport-Receipt`，请保留此头，禁止重定向。回调仅接受本地已核验的成功记录，按支付号、通道、商户、金额、收款地址、网络和时限复核。收到 HTTP 200 和 `success` 后停止重试。后台补查和回调统一由 MPAY 生命周期处理，重复成功不重复入账。

## 验证

在本机隔离收银页完成 [1.00 USDSP 测试链付款](https://blockscan-test.stapleport.com/tx/0x643d84727433f577e887f89950ec01ff1a0414d876d81bed2fd09db58e275789)。测试币仅用于演示，不触发商户入账或发货。

使用已安装 Composer 依赖的干净 MPAY V2 源码和独立临时 SQLite。离线测试覆盖原版插件工厂、支付模型、Webman 请求、下单与查询及回调结果校验器、后台补查、回调服务和支付成功的事务内处理。网络、费用结算、事件、队列和日志使用测试替身。未运行完整商户站点或主网实付。

```sh
MPAY_ROOT=/absolute/path/to/mpay_v2 sh tests/check.sh
cd ui && npm ci --ignore-scripts && npm test && npm run build
```

收银页基于 [Collect Checkout](https://github.com/ZWJKFLC/collect-checkout)，已附构建产物。许可见 LICENSE 和 THIRD_PARTY.txt。

Need help with setup or a test payment? Use `/ask` in [Collect support on Discord](https://discord.gg/R2mCNM9GgT). Keep keys, checkout links and customer details private.
