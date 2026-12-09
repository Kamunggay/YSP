import assert from 'node:assert/strict';
import test from 'node:test';
import { createReadQueue } from '../src/api/readQueue.ts';

test('equivalent reads share a request and an in-flight invalidation reads again', async () => {
  const read = createReadQueue();
  const beforeNotice = Promise.withResolvers<string>();
  let reads = 0;

  const first = read('chapter-a/ipcs', 0, () => {
    reads += 1;
    return beforeNotice.promise;
  });
  assert.equal(read('chapter-a/ipcs', 0, async () => 'duplicate'), first);
  const afterNotice = read('chapter-a/ipcs', 1, async () => {
    reads += 1;
    return 'current';
  });
  assert.equal(read('chapter-a/ipcs', 1, async () => 'duplicate'), afterNotice);
  assert.equal(await read('chapter-b/ipcs', 0, async () => 'other chapter'), 'other chapter');
  assert.equal(reads, 1);
  beforeNotice.resolve('old');
  assert.equal(await first, 'old');
  assert.equal(await afterNotice, 'current');
  assert.equal(reads, 2);
  assert.equal(await read('chapter-a/ipcs', 1, async () => 'fresh request'), 'fresh request');
});
