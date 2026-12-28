import { jest } from '@jest/globals';

const listeners: [string, EventListener][] = [];

/**
 * Starts the service worker again, as the browser does for an event after it stopped it: nothing is left in memory.
 */
export default async function startWorker(): Promise<void> {
  listeners.splice(0).forEach(([type, listener]) => self.removeEventListener(type, listener));
  jest.resetModules();

  const add = jest.spyOn(self, 'addEventListener');

  try {
    await import('../../sw/sw');
    listeners.push(...(add.mock.calls as unknown as [string, EventListener][]));
  } finally {
    add.mockRestore();
  }
}
