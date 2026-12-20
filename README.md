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

## 安装到隔离测试站

1. 使用单机部署和独立 HTTPS 域名。准备 MPAY V2 原有依赖、64 位 PHP 8.2+、cURL、PDO SQLite 和 mbstring。Webman、PHP-FPM 和 CLI 需能读写同一个私有目录，建议用同一服务用户执行，保持系统时间同步。保留完整的宿主插件目录并备份数据库。合并本包的 `app/`、`public/` 至 MPAY 根目录对应层级，再复制 `stapleport-scan.php` 和 `settings.example.php` 至根目录。遇到同名文件先检查差异。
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
