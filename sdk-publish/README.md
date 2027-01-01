# adsbooster-js-sdk

Official JavaScript / TypeScript client for the **Adsbooster.net REST API v1** —
campaigns, multi-network social publishing, server-side CAPI conversions,
credits and webhooks. Zero dependencies, Node ≥ 18 and modern browsers.

> v1.2.1 — the `client.ugc` namespace was removed: the AI UGC image studio was
> retired. Attach creatives by URL via `posts.create({ media_url })`. The
> build served at `/api/v1/sdk/adsbooster.js` is byte-identical to the npm
> UMD build (`api/v1/sdk/adsbooster.js` ≙ this package's `adsbooster.js`).

## Install

```bash
npm install adsbooster-js-sdk
```

Browser (served by your Adsbooster deployment):

```html
<script src="https://adsbooster.net/api/v1/sdk/adsbooster.js"></script>
```

## Quick start

```js
import { Adsbooster } from 'adsbooster-js-sdk';

const client = new Adsbooster({ apiKey: process.env.ADSBOOSTER_API_KEY });

const bal   = await client.credits.balance();
const camp  = await client.campaigns.create({
  name: 'Q1 Drop', platform: 'meta', objective: 'conversions', budget_amount: 25000
});
await client.posts.create({
  platform: 'tiktok',
  caption: 'New drop 🚀 #ad',
  media_url: 'https://cdn.example.com/drop.mp4'
});
```

All amounts are **Nigerian Naira (₦)** — the platform currency end-to-end.

## Namespaces

| Namespace | Methods |
|---|---|
| `client.campaigns` | `list({page,limit,status})` · `get(id)` · `create(payload)` · `update(id,payload)` · `pause(id)` · `resume(id)` |
| `client.posts` | `list()` · `get(id)` · `create({platform,caption,media_url,media_type})` · `remove(id)` |
| `client.credits` | `balance()` |
| `client.directory` | `list({category,q,limit})` · `createListing(payload)` |
| `client.reviews` | `list()` · `submit({rating,review_text})` |
| `client.capi` | `track(payload)` — forward a server-side conversion event (requires `pixel_token`) · `scriptUrl()` — browser tracking script URL |
| `client.webhooks` | `list()` · `test(url)` — signed test ping to a registered endpoint · `testPingUrl(url)` — deprecated console URL builder |
| `Adsbooster.webhooks` (module export) | `sign(rawBody, secret)` / `verify(rawBody, signature, secret)` — Node-only HMAC helpers (`require('adsbooster-js-sdk').webhooks`) |
| `client.publicAnalytics` | `feed(view)` — public aggregate feed, no auth |
| `client.integrations` | Node.js only, optional deps: `geminiGenerateText({prompt, apiKey})` · `groqChat({messages, apiKey})` · `flutterwaveClient({secretKey})` — uses YOUR provider keys, called from your server |

Retries on 429/5xx are automatic; every error throws `AdsboosterError` with
`status`, `code` and the last seen `rateLimit` snapshot.

## License

MIT — © Adsbooster.net. Built in Lagos, Nigeria.
