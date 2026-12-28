/**
 * Stands in for the browser's cache storage, which jsdom lacks. Only what the service worker uses.
 */
export default function cacheStorage() {
  const stored = new Map<string, string>();
  const answer = (text?: string) => (text === undefined ? undefined : { text: async () => text });

  return {
    clear: () => stored.clear(),
    match: async (url: string, { cacheName }: { cacheName: string }) => answer(stored.get(`${cacheName} ${url}`)),
    open: async (cacheName: string) => ({
      put: async (url: string, response: { body: string }) => void stored.set(`${cacheName} ${url}`, response.body),
    }),
  };
}

// jsdom has no Response either.
export class FakeResponse {
  constructor(public body: string) {}
}
