import { jest, afterEach, test, expect } from '@jest/globals';
import loadOptional from '../../src/forum/helpers/loadOptional';

const flush = () => new Promise((resolve) => setTimeout(resolve));

afterEach(() => {
  jest.restoreAllMocks();
});

test('runs the loaded feature, then redraws', async () => {
  const calls: string[] = [];
  jest.spyOn(m, 'redraw').mockImplementation(() => calls.push('redraw'));

  loadOptional(async () => ({ default: () => calls.push('init') }));
  await flush();

  expect(calls).toEqual(['init', 'redraw']);
});

test('a failed import is logged', async () => {
  const error = jest.spyOn(console, 'error').mockImplementation(() => {});
  const failure = new TypeError('e[r] is not a function');

  loadOptional(() => Promise.reject(failure));
  await flush();

  expect(error).toHaveBeenCalledWith(expect.any(String), failure);
});

test('a feature that throws while setting up is logged too', async () => {
  const error = jest.spyOn(console, 'error').mockImplementation(() => {});
  const failure = new Error('broken');

  loadOptional(async () => ({
    default: () => {
      throw failure;
    },
  }));
  await flush();

  expect(error).toHaveBeenCalledWith(expect.any(String), failure);
});
