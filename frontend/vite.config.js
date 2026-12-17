import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'

export default defineConfig({
  base: '/build/',
  plugins: [vue(), tailwindcss()],
  build: { outDir: '../public/build', emptyOutDir: true },
})
