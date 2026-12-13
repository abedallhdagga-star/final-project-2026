# Cowork Hub — web app

Next.js 16 front end for the Cowork Hub API. Setup, architecture and deployment are described in
[`../README.md`](../README.md).

```sh
cp .env.example .env.local   # API_INTERNAL_URL points at the API (default http://localhost:4000)
npm ci
npm run dev                  # http://localhost:3000
npm run lint && npm run build
```
