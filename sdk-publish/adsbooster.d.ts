declare module 'adsbooster-js-sdk' {
  export interface AdsboosterOptions {
    apiKey: string;
    baseUrl?: string;
    timeout?: number;
    maxRetries?: number;
  }
  export class AdsboosterError extends Error {
    status: number;
    code: string;
    rateLimit?: { limit: number; remaining: number; reset: number };
  }
  export class Adsbooster {
    VERSION: string;
    constructor(options: AdsboosterOptions);
    campaigns: {
      list(opts?: { page?: number; limit?: number; status?: string }): Promise<any>;
      get(id: number | string): Promise<any>;
      create(payload: Record<string, unknown>): Promise<any>;
      update(id: number | string, payload: Record<string, unknown>): Promise<any>;
      pause(id: number | string): Promise<any>;
      resume(id: number | string): Promise<any>;
    };
    posts: {
      list(): Promise<any>;
      get(id: number | string): Promise<any>;
      create(payload: { platform: string; caption: string; media_url?: string; media_type?: string }): Promise<any>;
      remove(id: number | string): Promise<any>;
    };
    credits: { balance(): Promise<any> };
    directory: {
      list(opts?: { category?: string; q?: string; limit?: number }): Promise<any>;
      createListing(payload: Record<string, unknown>): Promise<any>;
    };
    reviews: {
      list(): Promise<any>;
      submit(payload: { rating: number; review_text?: string }): Promise<any>;
    };
    capi: { forward(payload: Record<string, unknown>): Promise<any> };
    webhooks: {
      list(): Promise<any>;
      create(payload: { url: string }): Promise<any>;
      remove(id: number | string): Promise<any>;
    };
    publicAnalytics: { feed(view?: string): Promise<any> };
  }
}
