# Peanut Admin 蒸汽版

这是官方模块应用内的 uni-app x 开发工程。入口为 `main.uts`，首页在 `pages/index/index.uvue`，页面通过 `pages.json` 登记。当前联调范围是公开站点配置、会员登录与资料读取、退出登录、资讯搜索和详情。会员登录状态保存在本次运行的内存中。

在本目录运行 `pnpm install --frozen-lockfile`。原生或跨域开发按 `.env.example` 设置 `VITE_APP_BASE_URL`，填入本应用的会员 API 地址。Web 同源部署可使用项目后台的 `/mobile/` 入口。

本地 H5 构建使用 `pnpm run build:h5`，默认输出至 `dist/build/h5`。调用方可传 `--outDir`，指定自己的移动端静态目录。

用 HBuilder V 5.38 打开本目录，通过「运行」选择目标平台。`manifest.json` 已开启蒸汽模式，正式发行前在项目配置中绑定该应用的 DCloud AppID。验证 App 的蒸汽渲染时使用原生 App 目标。[DCloud 蒸汽模式文档](https://doc.dcloud.net.cn/uni-app-x/app-vapor.html)
