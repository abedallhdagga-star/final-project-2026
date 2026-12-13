import path from "node:path";
import type { NextConfig } from "next";

// The browser always calls the API on the same origin (/api/*), so the refresh-token
// cookie stays first-party and no CORS is needed. Next.js proxies to the backend.
const apiUrl = process.env.API_INTERNAL_URL ?? "http://localhost:4000";

const nextConfig: NextConfig = {
  output: "standalone",
  // This app lives inside a larger repository: pin the tracing/workspace root so the
  // standalone server lands at .next/standalone/server.js.
  outputFileTracingRoot: path.join(__dirname),
  poweredByHeader: false,
  turbopack: {
    root: path.join(__dirname),
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
  async rewrites() {
    return [{ source: "/api/:path*", destination: `${apiUrl}/api/:path*` }];
  },
  async headers() {
    return [
      {
        source: "/:path*",
        headers: [
          { key: "X-Frame-Options", value: "DENY" },
          { key: "X-Content-Type-Options", value: "nosniff" },
          { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
        ],
      },
    ];
  },
};

export default nextConfig;
