// Single place that talks to the PHP backend.
// - Real site: requests go to VITE_API_BASE (set it in a .env file).
// - Demo build (npm run build:demo): requests are answered in the browser by
//   src/demo/demoApi.js, so no server or database is needed.
export const IS_DEMO = import.meta.env.VITE_DEMO === "true";
const API_BASE = import.meta.env.VITE_API_BASE || "http://localhost/technosoft-api";

export async function apiFetch(path, options) {
  if (IS_DEMO) {
    const { demoFetch } = await import("./demo/demoApi");
    return demoFetch(path, options);
  }
  // The session cookie tells the server who is logged in.
  return fetch(`${API_BASE}${path}`, { credentials: "include", ...options });
}
