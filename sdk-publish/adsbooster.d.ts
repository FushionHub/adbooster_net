declare module 'adsbooster-js-sdk' {
  export interface AdsboosterOptions {
    apiKey: string;
    baseUrl?: string;
    timeout?: number;
    maxRetries?: number;
  }
  export interface RateLimitInfo {
    limit: number;
    remaining: number | null;
    reset: number | null;
    retryAfter?: string | null;
  }
  export interface RequestOptions {
    /** Sent as Idempotency-Key on POST /campaigns.php and /posts.php (replays the first response). */
    idempotencyKey?: string;
    publicEndpoint?: boolean;
  }
  export class AdsboosterError extends Error {
    status: number;
    code: string | null;
    details: any;
    rateLimit: RateLimitInfo | null;
    retryAfter: string | number | null;
    isRateLimit: boolean;
  }
  export class Adsbooster {
    VERSION: string;
    lastRateLimit: RateLimitInfo | null;
    constructor(options: AdsboosterOptions);
    request(method: string, path: string, body?: unknown, options?: RequestOptions): Promise<any>;
    campaigns: {
      list(opts?: { page?: number; limit?: number; status?: string }): Promise<any>;
      get(id: number | string): Promise<any>;
      create(payload: Record<string, unknown>, options?: RequestOptions): Promise<any>;
      update(id: number | string, payload: Record<string, unknown>): Promise<any>;
      pause(id: number | string): Promise<any>;
      resume(id: number | string): Promise<any>;
    };
    posts: {
      list(opts?: { page?: number; limit?: number; status?: string }): Promise<any>;
      get(id: number | string): Promise<any>;
      create(payload: { platform: string; caption: string; media_url?: string; media_type?: string }, options?: RequestOptions): Promise<any>;
      remove(id: number | string): Promise<any>;
    };
    credits: { balance(): Promise<any> };
    directory: {
      list(opts?: { category?: string; q?: string; limit?: number }): Promise<any>;
      createListing(payload: Record<string, unknown>): Promise<any>;
    };
    reviews: {
      list(opts?: { limit?: number }): Promise<any>;
      submit(payload: { rating: number; review_text?: string; title?: string }): Promise<any>;
    };
    capi: {
      track(payload: { pixel_token: string; event_name?: string; [key: string]: unknown }): Promise<any>;
      scriptUrl(): string;
    };
    webhooks: {
      list(): Promise<any>;
      test(targetUrl: string): Promise<any>;
      /** @deprecated Prefer test() */
      testPingUrl(targetUrl: string): Promise<string>;
    };
    publicAnalytics: {
      feed(view?: string): Promise<any>;
      totals(): Promise<any>;
    };
    integrations: {
      detect(): { gemini: boolean; flutterwave: boolean; groq: boolean };
      geminiGenerateText(payload: { prompt: string; apiKey: string; model?: string }): Promise<any>;
      groqChat(payload: { messages: Array<{ role: string; content: string }>; apiKey: string; model?: string }): Promise<any>;
      flutterwaveClient(payload: { secretKey: string }): Promise<any>;
    };
  }
  export const VERSION: string;
  export const AI_CREDITS_PER_USD: number;
  export const webhooks: {
    sign(body: string, secret: string, timestamp?: number, id?: string): string;
    verify(body: string, secret: string, signature: string, timestamp?: number, id?: string): boolean;
  };
  const adsbooster: typeof Adsbooster;
  export default adsbooster;
}
