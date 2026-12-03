import { defineConfig, loadEnv } from 'vite'
import uni from '@dcloudio/vite-plugin-uni'

export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  const proxyTarget = env.VITE_API_PROXY_TARGET
  const paths = ['/api', '/installapi', '/brand', '/storage']
  return {
    plugins: [(uni.default ?? uni)()],
    build: { emptyOutDir: true },
    server: {
      host: '127.0.0.1',
      port: 5174,
      strictPort: true,
      proxy: proxyTarget
        ? Object.fromEntries(paths.map((path) => [path, { target: proxyTarget, changeOrigin: false }]))
        : undefined,
    },
  }
})
