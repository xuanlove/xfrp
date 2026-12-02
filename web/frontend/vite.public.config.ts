import { fileURLToPath, URL } from 'node:url'

import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import ElementPlus from 'unplugin-element-plus/vite'
import AutoImport from 'unplugin-auto-import/vite'
import Components from 'unplugin-vue-components/vite'
import { ElementPlusResolver } from 'unplugin-vue-components/resolvers'

// XFrp 前台公开页构建配置
// 输入：public.html → src/public-app/main.ts
// 输出：../public/（根目录），部署在 /
// 与 admin SPA 互不干扰（admin 输出到 ../public/admin/）
export default defineConfig(({ command }) => ({
  base: command === 'build' ? '/' : '/',
  root: fileURLToPath(new URL('.', import.meta.url)),
  plugins: [
    vue(),
    ElementPlus({}),
    AutoImport({
      resolvers: [ElementPlusResolver()],
    }),
    Components({
      resolvers: [ElementPlusResolver()],
    }),
  ],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  css: {
    preprocessorOptions: {
      scss: {
        api: 'modern',
      },
    },
  },
  build: {
    outDir: '../public',
    emptyOutDir: false, // 不清空，避免删除 admin/ 目录
    assetsDir: 'static/public',
    chunkSizeWarningLimit: 1000,
    minify: 'terser',
    terserOptions: {
      compress: {
        drop_console: true,
        drop_debugger: true,
      },
    },
    rollupOptions: {
      input: fileURLToPath(new URL('./public.html', import.meta.url)),
      output: {
        entryFileNames: 'static/public/[name]-[hash].js',
        chunkFileNames: 'static/public/[name]-[hash].js',
        assetFileNames: 'static/public/[name]-[hash].[ext]',
      },
    },
  },
  server: {
    port: 5174,
    host: '127.0.0.1',
    proxy: {
      '/api': {
        target: 'http://127.0.0.1:8765',
        changeOrigin: true,
      },
      '/admin': {
        target: 'http://127.0.0.1:8765',
        changeOrigin: true,
      },
    },
  },
}))
