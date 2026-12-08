import assert from 'node:assert/strict';
import test from 'node:test';
import type { Stage1EventNotice } from '../src/api/types.ts';
import { Stage1ReverbClient, type RealtimeStatus } from '../src/realtime/reverbClient.ts';
import { memoryDraftStore } from '../src/state/memoryDraftStore.ts';

const CHAPTER_A = '5847e18f-e3de-4976-8242-b0a3a339934a';
const CHAPTER_B = '9c4c2f92-1a42-49d0-9b48-34a1a9498761';
const USER_GLENN = '1f2e3d4c-5b6a-4789-8abc-def012345678';
const PO_RESOURCE_ID = '5d4b4ecc-45b2-48ab-9e0c-9b447da1668f';
const BOOTH_RESOURCE_ID = '7b2a3c4d-5e6f-4123-9456-abcdef123456';

interface SentFrame {
  event: string;
  data?: Record<string, unknown>;
}

class FakeWebSocket {
  static readonly CONNECTING = 0;
  static readonly OPEN = 1;
  static readonly CLOSING = 2;
  static readonly CLOSED = 3;
  static instances: FakeWebSocket[] = [];

  readonly url: string;
  readyState = FakeWebSocket.OPEN;
  sent: SentFrame[] = [];
  onmessage: ((event: { data: string }) => void) | null = null;
  onclose: (() => void) | null = null;
  onerror: (() => void) | null = null;

  constructor(url: string) {
    this.url = url;
    FakeWebSocket.instances.push(this);
  }

  send(raw: string): void {
    this.sent.push(JSON.parse(raw) as SentFrame);
  }

  close(): void {
    this.readyState = FakeWebSocket.CLOSED;
  }

  receive(event: string, data: unknown, channel?: string): void {
    this.onmessage?.({ data: JSON.stringify({ event, data, channel }) });
  }

  dropFromServer(): void {
    this.readyState = FakeWebSocket.CLOSED;
    this.onclose?.();
  }
}

function flushMicrotasks(): Promise<void> {
  return new Promise((resolve) => {
    setImmediate(resolve);
  });
}

function makePoNotice(chapterId: string, eventId: string, version: number): Stage1EventNotice {
  return {
    event_id: eventId,
    event_name: 'stage2.purchase-order.changed.v1',
    committed_at: '2026-12-08T14:51:24.108999Z',
    chapter_id: chapterId,
    resource_kind: 'purchase_order',
    resource_id: PO_RESOURCE_ID,
    resource_version: version,
    material_version: 1,
  };
}

function makeStage4BoothNotice(chapterId: string, eventId: string, version: number): Stage1EventNotice {
  return {
    event_id: eventId,
    event_name: 'stage4.booth.changed.v1',
    committed_at: '2026-12-08T14:52:00.000001Z',
    chapter_id: chapterId,
    resource_kind: 'booth',
    resource_id: BOOTH_RESOURCE_ID,
    resource_version: version,
    material_version: 1,
  };
}

function setupBrowserGlobals() {
  const prevWindow = globalThis.window;
  const prevWebSocket = globalThis.WebSocket;
  const prevFetch = globalThis.fetch;
  const prevDocument = globalThis.document;

  FakeWebSocket.instances = [];
  let nextTimerId = 1;
  const timers = new Map<number, { delay: number; fn: () => void }>();

  const fakeWindow = {
    location: { protocol: 'http:', host: 'localhost:18087' },
    setTimeout(fn: () => void, delay = 0): number {
      const id = nextTimerId++;
      timers.set(id, { delay, fn });
      return id;
    },
    clearTimeout(id: number): void {
      timers.delete(id);
    },
  };

  Object.defineProperty(globalThis, 'window', { value: fakeWindow, configurable: true, writable: true });
  Object.defineProperty(globalThis, 'WebSocket', { value: FakeWebSocket, configurable: true, writable: true });
  Object.defineProperty(globalThis, 'document', {
    value: { cookie: 'XSRF-TOKEN=test-token' },
    configurable: true,
    writable: true,
  });
  Object.defineProperty(globalThis, 'fetch', {
    value: async (input: string | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/notification-subscriptions/authorize')) {
        return {
          ok: true,
          status: 200,
          headers: new Headers(),
          json: async () => ({ auth: 'ysp-stage1:signed-auth' }),
        };
      }
      return {
        ok: true,
        status: 200,
        headers: new Headers(),
        json: async () => ({}),
      };
    },
    configurable: true,
    writable: true,
  });

  return {
    timers,
    runTimers(): void {
      for (const [id, entry] of Array.from(timers.entries())) {
        timers.delete(id);
        entry.fn();
      }
    },
    restore(): void {
      Object.defineProperty(globalThis, 'window', { value: prevWindow, configurable: true, writable: true });
      Object.defineProperty(globalThis, 'WebSocket', { value: prevWebSocket, configurable: true, writable: true });
      Object.defineProperty(globalThis, 'fetch', { value: prevFetch, configurable: true, writable: true });
      Object.defineProperty(globalThis, 'document', { value: prevDocument, configurable: true, writable: true });
      memoryDraftStore.purgeAll();
    },
  };
}

test('reused socket processes pings, subscription confirmations, and Stage 2/4 notices after chapter switching', async () => {
  const env = setupBrowserGlobals();
  try {
    const statuses: Array<{ status: RealtimeStatus; detail?: string }> = [];
    const notices: Stage1EventNotice[] = [];
    const stage4Events: string[][] = [];
    let resyncCount = 0;

    const client = new Stage1ReverbClient({
      onStatus: (status, detail) => statuses.push({ status, detail }),
      onNotice: (notice) => notices.push(notice),
      onStage4Domains: (domains) => stage4Events.push(domains),
      onResyncNeeded: () => {
        resyncCount += 1;
      },
    });

    client.connect(USER_GLENN, CHAPTER_A);
    assert.equal(FakeWebSocket.instances.length, 1);
    const socket = FakeWebSocket.instances[0];

    socket.receive('pusher:connection_established', JSON.stringify({ socket_id: '101.1' }));
    await flushMicrotasks();

    const userChannel = `private-stage1.user.${USER_GLENN}`;
    const chapterAChannel = `private-stage1.chapter.${CHAPTER_A}.user.${USER_GLENN}`;
    const chapterBChannel = `private-stage1.chapter.${CHAPTER_B}.user.${USER_GLENN}`;

    assert.ok(socket.sent.some((f) => f.event === 'pusher:subscribe' && f.data?.channel === chapterAChannel));
    socket.receive('pusher_internal:subscription_succeeded', {}, userChannel);
    socket.receive('pusher_internal:subscription_succeeded', {}, chapterAChannel);
    await flushMicrotasks();
    assert.equal(resyncCount, 1);

    // Switch A -> B -> A on the same socket.
    client.connect(USER_GLENN, CHAPTER_B);
    await flushMicrotasks();
    assert.equal(FakeWebSocket.instances.length, 1);
    assert.ok(socket.sent.some((f) => f.event === 'pusher:unsubscribe' && f.data?.channel === chapterAChannel));
    assert.ok(socket.sent.some((f) => f.event === 'pusher:subscribe' && f.data?.channel === chapterBChannel));

    // Late subscription confirmation for unsubscribed chapter A must be ignored.
    const statusCountBeforeStaleSub = statuses.length;
    socket.receive('pusher_internal:subscription_succeeded', {}, chapterAChannel);
    assert.equal(statuses.length, statusCountBeforeStaleSub);

    client.connect(USER_GLENN, CHAPTER_A);
    await flushMicrotasks();
    assert.equal(FakeWebSocket.instances.length, 1);

    socket.receive('pusher_internal:subscription_succeeded', {}, chapterAChannel);
    await flushMicrotasks();
    assert.equal(statuses.at(-1)?.status, 'connected');
    assert.equal(resyncCount, 2);

    // Ping/pong continues working on reused socket.
    socket.receive('pusher:ping', {});
    assert.equal(socket.sent.some((f) => f.event === 'pusher:pong'), true);

    // Foreign-chapter notice is filtered; active Chapter A Stage 2 & Stage 4 notices are delivered.
    const foreignNotice = makePoNotice(CHAPTER_B, '11111111-1111-4111-8111-111111111111', 1);
    socket.receive(foreignNotice.event_name, JSON.stringify(foreignNotice), chapterAChannel);
    assert.equal(notices.length, 0);

    const poNotice = makePoNotice(CHAPTER_A, '22222222-2222-4222-8222-222222222222', 3);
    socket.receive(poNotice.event_name, JSON.stringify(poNotice), chapterAChannel);
    assert.deepEqual(notices, [poNotice]);

    const boothNotice = makeStage4BoothNotice(CHAPTER_A, '33333333-3333-4333-8333-333333333333', 2);
    socket.receive(boothNotice.event_name, JSON.stringify(boothNotice), chapterAChannel);
    assert.equal(notices.length, 2);
    assert.equal(stage4Events.length, 2);
    assert.ok(stage4Events[1].includes('booths'));

    client.disconnect();
  } finally {
    env.restore();
  }
});

test('transient close on reused socket triggers reconnect and preserves unsaved drafts', async () => {
  const env = setupBrowserGlobals();
  try {
    const statuses: RealtimeStatus[] = [];
    const notices: Stage1EventNotice[] = [];
    let resyncCount = 0;

    memoryDraftStore.saveDraft({
      userId: USER_GLENN,
      chapterId: CHAPTER_A,
      formKey: 'internal_rf',
      label: 'Internal RF Draft',
      baseVersion: null,
      payloadJson: JSON.stringify({ justification: 'Need 112 kits for chapter outreach' }),
      pendingActionKey: null,
    });

    const client = new Stage1ReverbClient({
      onStatus: (status) => statuses.push(status),
      onNotice: (notice) => notices.push(notice),
      onResyncNeeded: () => {
        resyncCount += 1;
      },
    });

    client.connect(USER_GLENN, CHAPTER_A);
    const socket1 = FakeWebSocket.instances[0];
    socket1.receive('pusher:connection_established', JSON.stringify({ socket_id: '201.1' }));
    await flushMicrotasks();

    // Reuse socket across chapter switch A -> B -> A.
    client.connect(USER_GLENN, CHAPTER_B);
    await flushMicrotasks();
    client.connect(USER_GLENN, CHAPTER_A);
    await flushMicrotasks();
    socket1.receive('pusher_internal:subscription_succeeded', {}, `private-stage1.chapter.${CHAPTER_A}.user.${USER_GLENN}`);
    await flushMicrotasks();

    // Drop the reused socket unexpectedly.
    socket1.dropFromServer();
    await flushMicrotasks();

    assert.equal(statuses.at(-1), 'stale_reconnect');
    assert.equal(resyncCount, 2);
    assert.equal(env.timers.size, 1);
    const scheduled = Array.from(env.timers.values())[0];
    assert.equal(scheduled.delay, 4000);

    // Unsaved draft stays intact across disconnect.
    const draftDuringOutage = memoryDraftStore.getDraft(USER_GLENN, CHAPTER_A, 'internal_rf');
    assert.ok(draftDuringOutage);
    assert.match(draftDuringOutage.payloadJson, /Need 112 kits for chapter outreach/);

    // Timer fires and opens a replacement WebSocket.
    env.runTimers();
    assert.equal(FakeWebSocket.instances.length, 2);
    const socket2 = FakeWebSocket.instances[1];
    socket2.receive('pusher:connection_established', JSON.stringify({ socket_id: '201.2' }));
    await flushMicrotasks();
    socket2.receive('pusher_internal:subscription_succeeded', {}, `private-stage1.chapter.${CHAPTER_A}.user.${USER_GLENN}`);
    await flushMicrotasks();

    assert.equal(statuses.at(-1), 'connected');
    assert.equal(resyncCount, 3);

    // Late message on old closed socket1 is ignored; notice on socket2 is delivered.
    const staleNotice = makePoNotice(CHAPTER_A, '44444444-4444-4444-8444-444444444444', 4);
    socket1.receive(staleNotice.event_name, JSON.stringify(staleNotice));
    assert.equal(notices.length, 0);

    const liveNotice = makePoNotice(CHAPTER_A, '55555555-5555-4555-8555-555555555555', 5);
    socket2.receive(liveNotice.event_name, JSON.stringify(liveNotice));
    assert.deepEqual(notices, [liveNotice]);

    const draftAfterReconnect = memoryDraftStore.getDraft(USER_GLENN, CHAPTER_A, 'internal_rf');
    assert.ok(draftAfterReconnect);
    assert.match(draftAfterReconnect.payloadJson, /Need 112 kits for chapter outreach/);

    client.disconnect();
  } finally {
    env.restore();
  }
});

test('disconnect and chapter switch during pending resync prevent stale blocking or stray reconnects', async () => {
  const env = setupBrowserGlobals();
  try {
    const notices: Stage1EventNotice[] = [];
    let resolvePendingResync: (() => void) | null = null;

    const client = new Stage1ReverbClient({
      onStatus: () => {},
      onNotice: (notice) => notices.push(notice),
      onResyncNeeded: () =>
        new Promise<void>((resolve) => {
          resolvePendingResync = resolve;
        }),
    });

    client.connect(USER_GLENN, CHAPTER_A);
    const socket = FakeWebSocket.instances[0];
    socket.receive('pusher:connection_established', JSON.stringify({ socket_id: '301.1' }));
    await flushMicrotasks();
    socket.receive('pusher_internal:subscription_succeeded', {}, `private-stage1.chapter.${CHAPTER_A}.user.${USER_GLENN}`);

    // While Chapter A's resync is still pending, switch to Chapter B.
    client.connect(USER_GLENN, CHAPTER_B);
    await flushMicrotasks();
    resolvePendingResync?.();
    await flushMicrotasks();

    // Notice for Chapter B must NOT be trapped by resyncInProgress from Chapter A.
    const bNotice = makePoNotice(CHAPTER_B, '66666666-6666-4666-8666-666666666666', 1);
    socket.receive(bNotice.event_name, JSON.stringify(bNotice));
    assert.deepEqual(notices, [bNotice]);

    // Intentional disconnect suppresses subsequent close/message callbacks and timers.
    client.disconnect();
    socket.dropFromServer();
    assert.equal(env.timers.size, 0);
  } finally {
    env.restore();
  }
});
