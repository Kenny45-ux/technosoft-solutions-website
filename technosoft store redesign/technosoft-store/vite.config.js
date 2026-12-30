import process from 'node:process'
import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  // `npm run build:demo` / `npm run dev:demo` turn on demo mode.
  const demo = mode === 'demo'
  process.env.VITE_DEMO = String(demo)
  process.env.VITE_ROBOTS = demo ? 'noindex' : 'index,follow'

  return {
    plugins: [react()],
    server: {
      host: true,
      allowedHosts: true,
    },
  }
})
