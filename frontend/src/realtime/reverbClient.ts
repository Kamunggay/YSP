import { apiAuthorizeChannel, ContractApiError } from '../api/client.ts';
import type { Stage1EventNotice } from '../api/types.ts';
import {
  isSupportedStageEventName,
  Stage2NoticeTracker,
} from './stage2NoticeRouter.ts';
import {
  getStage4RefreshDomainsForNotice,
  isStage4EventName,
  Stage4NoticeTracker,
  type Stage4RefreshDomain,
} from './stage4NoticeRouter.ts';

export type RealtimeStatus = 'disconnected' | 'connecting' | 'connected' | 'stale_reconnect' | 'denied';

interface PusherFrame {
  event: string;
  channel?: string;
  data?: unknown;
}

const DEFAULT_REVERB_KEY = 'ysp-stage1';

export class Stage1ReverbClient {
  private socket: WebSocket | null = null;
  private socketId: string | null = null;
  private userId: string | null = null;
  private chapterId: string | null = null;
  private generation = 0;
  private readonly noticeTracker = new Stage2NoticeTracker();
  private readonly stage4Tracker = new Stage4NoticeTracker();
  private reconnectTimer: number | null = null;
  private intentionalClose = false;
  private subscribedChannels = new Set<string>();
  private reconnecting = false;
  private acknowledgedChannels = new Set<string>();
  private pendingAuthorizations = new Map<string, Promise<string>>();
  private recovery: Promise<void> | null = null;

  private readonly onStatus: (status: RealtimeStatus, detail?: string) => void;
  private readonly onNotice: (notice: Stage1EventNotice) => void;
  private readonly onResyncNeeded: (isCurrent: () => boolean, authorized: boolean) => Promise<void> | void;
  private readonly onStage4Domains?: (domains: Stage4RefreshDomain[], notice?: Stage1EventNotice) => void;

  constructor(options: {
    onStatus: (status: RealtimeStatus, detail?: string) => void;
    onNotice: (notice: Stage1EventNotice) => void;
    onResyncNeeded: (isCurrent: () => boolean, authorized: boolean) => Promise<void> | void;
    onStage4Domains?: (domains: Stage4RefreshDomain[], notice?: Stage1EventNotice) => void;
  }) {
    this.onStatus = options.onStatus;
    this.onNotice = options.onNotice;
    this.onResyncNeeded = options.onResyncNeeded;
    this.onStage4Domains = options.onStage4Domains;
  }

  getStage4Tracker(): Stage4NoticeTracker {
    return this.stage4Tracker;
  }

  runResyncCatchUp(expectedGen = this.generation): Promise<void> {
    if (expectedGen !== this.generation || !this.reconnecting || !this.subscriptionsReady()) {
      return Promise.resolve();
    }
    if (this.recovery) return this.recovery;

    this.recovery = Promise.resolve().then(() => this.onRecovery(expectedGen, true));
    return this.recovery;
  }

  private async onRecovery(expectedGen: number, authorized: boolean): Promise<void> {
    try {
      if (expectedGen !== this.generation) return;
      await this.onResyncNeeded(() => expectedGen === this.generation, authorized);
      if (!authorized || expectedGen !== this.generation) return;
      const drained = this.stage4Tracker.drainReconnectHints();
      if (drained.length > 0) this.onStage4Domains?.(drained);
      this.reconnecting = false;
      this.onStatus('connected');
    } catch {
      if (expectedGen === this.generation) {
        this.onStatus('stale_reconnect', 'Recovery reads failed. Retrying.');
        this.scheduleReconnect(expectedGen);
      }
    } finally {
      if (expectedGen === this.generation) this.recovery = null;
    }
  }

  private subscriptionsReady(): boolean {
    return this.acknowledgedChannels.has(`private-stage1.user.${this.userId}`) &&
      (!this.chapterId || this.acknowledgedChannels.has(`private-stage1.chapter.${this.chapterId}.user.${this.userId}`));
  }

  private finishSubscriptions(): void {
    if (!this.subscriptionsReady()) return;
    if (this.reconnecting) {
      void this.runResyncCatchUp();
    } else {
      this.onStatus('connected');
    }
  }

  connect(userId: string, chapterId: string | null): void {
    const contextChanged = this.userId !== userId || this.chapterId !== chapterId;
    this.stage4Tracker.setContext(userId, chapterId);
    if (contextChanged) {
      this.noticeTracker.clear();
      this.recovery = null;
    }
    if (!contextChanged && this.socket && this.socket.readyState <= WebSocket.OPEN) {
      return;
    }

    this.generation += 1;
    this.userId = userId;
    this.chapterId = chapterId;

    if (this.socket && this.socket.readyState <= WebSocket.OPEN && this.socketId && !this.intentionalClose) {
      if (contextChanged && !this.reconnecting) this.onStatus('connecting');
      void this.syncSubscriptions(this.generation);
      return;
    }

    this.teardownSocketOnly();
    this.intentionalClose = false;
    this.onStatus(this.reconnecting ? 'stale_reconnect' : 'connecting');

    const proto = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
    const appKey = import.meta.env?.VITE_REVERB_APP_KEY || DEFAULT_REVERB_KEY;
    const url = `${proto}//${window.location.host}/app/${encodeURIComponent(appKey)}?protocol=7&client=ysp-stage1&version=1.0`;

    try {
      const ws = new WebSocket(url);
      this.socket = ws;

      ws.onmessage = (event) => {
        if (!this.isActiveSocket(ws) || typeof event.data !== 'string') {
          return;
        }
        let frame: PusherFrame;
        try {
          frame = JSON.parse(event.data) as PusherFrame;
        } catch {
          return;
        }

        if (frame.event === 'pusher:connection_established') {
          const parsed = typeof frame.data === 'string' ? (JSON.parse(frame.data) as { socket_id?: string }) : (frame.data as { socket_id?: string });
          if (parsed?.socket_id) {
            this.socketId = parsed.socket_id;
            void this.syncSubscriptions(this.generation);
          }
          return;
        }

        if (frame.event === 'pusher:ping') {
          ws.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
          return;
        }

        if (frame.event === 'pusher_internal:subscription_succeeded') {
          if (frame.channel && this.subscribedChannels.has(frame.channel)) {
            this.acknowledgedChannels.add(frame.channel);
            this.finishSubscriptions();
          }
          return;
        }

        if (isSupportedStageEventName(frame.event)) {
          let payload: unknown = frame.data;
          if (typeof frame.data === 'string') {
            try {
              payload = JSON.parse(frame.data) as unknown;
            } catch {
              return;
            }
          }
          if (isStage4EventName(frame.event)) {
            const evaluated4 = this.stage4Tracker.evaluate(payload, this.chapterId, this.userId);
            if (evaluated4.accepted) {
              if (this.reconnecting) {
                this.stage4Tracker.bufferReconnectHint(evaluated4.notice);
              } else {
                this.onNotice(evaluated4.notice);
                this.onStage4Domains?.(evaluated4.domains, evaluated4.notice);
              }
            }
            return;
          }
          const evaluated = this.noticeTracker.evaluate(payload, this.chapterId);
          if (evaluated.accepted) {
            if (evaluated.notice.event_name === 'stage1.authority.changed.v1') {
              this.noticeTracker.clear();
              this.stage4Tracker.clear();
            }
            this.onNotice(evaluated.notice);
            const s4Domains = getStage4RefreshDomainsForNotice(evaluated.notice);
            if (s4Domains.length > 0) {
              this.onStage4Domains?.(s4Domains, evaluated.notice);
            }
          }
        }
      };

      ws.onclose = () => {
        if (!this.isActiveSocket(ws)) {
          return;
        }
        const closeGen = ++this.generation;
        this.recovery = null;
        this.socket = null;
        this.socketId = null;
        this.subscribedChannels.clear();
        this.acknowledgedChannels.clear();
        this.pendingAuthorizations.clear();
        this.reconnecting = true;
        this.onStatus('stale_reconnect', 'WebSocket closed; waiting to restore private subscriptions.');
        this.scheduleReconnect(closeGen);
      };

      ws.onerror = () => {
        if (this.isActiveSocket(ws)) {
          this.onStatus('stale_reconnect', 'WebSocket transport error.');
        }
      };
    } catch {
      this.reconnecting = true;
      this.onStatus('stale_reconnect', 'WebSocket unavailable.');
      this.scheduleReconnect(this.generation);
    }
  }

  private isActiveSocket(ws: WebSocket): boolean {
    return ws === this.socket && !this.intentionalClose;
  }

  private scheduleReconnect(expectedGen: number): void {
    if (this.reconnectTimer !== null) {
      window.clearTimeout(this.reconnectTimer);
    }
    this.reconnectTimer = window.setTimeout(() => {
      this.reconnectTimer = null;
      if (expectedGen === this.generation && this.userId && !this.intentionalClose) {
        if (this.socket?.readyState === WebSocket.OPEN && this.socketId) {
          void this.syncSubscriptions(expectedGen);
        } else {
          this.connect(this.userId, this.chapterId);
        }
      }
    }, 4000);
  }

  disconnect(): void {
    this.generation += 1;
    this.intentionalClose = true;
    this.reconnecting = false;
    this.userId = null;
    this.chapterId = null;
    this.noticeTracker.clear();
    this.stage4Tracker.clear();
    this.recovery = null;
    this.teardownSocketOnly();
    this.onStatus('disconnected');
  }

  private teardownSocketOnly(): void {
    if (this.reconnectTimer !== null) {
      window.clearTimeout(this.reconnectTimer);
      this.reconnectTimer = null;
    }
    this.subscribedChannels.clear();
    this.acknowledgedChannels.clear();
    this.pendingAuthorizations.clear();
    this.socketId = null;
    if (this.socket) {
      try {
        this.socket.close();
      } catch {
        // ignore close failure
      }
      this.socket = null;
    }
  }

  private async syncSubscriptions(gen: number): Promise<void> {
    if (!this.socket || !this.socketId || !this.userId || gen !== this.generation) {
      return;
    }

    const socketId = this.socketId;
    const desired: Array<{ channel: string; authUrl: string }> = [
      {
        channel: `private-stage1.user.${this.userId}`,
        authUrl: '/api/v1/auth/notification-subscriptions/authorize',
      },
    ];
    if (this.chapterId) {
      desired.push({
        channel: `private-stage1.chapter.${this.chapterId}.user.${this.userId}`,
        authUrl: `/api/v1/chapters/${encodeURIComponent(this.chapterId)}/notification-subscriptions/authorize`,
      });
    }

    const desiredNames = new Set(desired.map((d) => d.channel));
    for (const existing of Array.from(this.subscribedChannels)) {
      if (!desiredNames.has(existing) && this.socket.readyState === WebSocket.OPEN) {
        this.socket.send(JSON.stringify({ event: 'pusher:unsubscribe', data: { channel: existing } }));
        this.subscribedChannels.delete(existing);
        this.acknowledgedChannels.delete(existing);
      }
    }

    await Promise.all(desired.map(async (target) => {
      if (this.subscribedChannels.has(target.channel) || gen !== this.generation) {
        return;
      }
      try {
        let authorization = this.pendingAuthorizations.get(target.channel);
        if (!authorization) {
          authorization = apiAuthorizeChannel(target.authUrl, {
            socket_id: socketId,
            channel_name: target.channel,
          }).finally(() => {
            if (this.pendingAuthorizations.get(target.channel) === authorization) {
              this.pendingAuthorizations.delete(target.channel);
            }
          });
          this.pendingAuthorizations.set(target.channel, authorization);
        }
        const auth = await authorization;
        if (gen !== this.generation || !this.socket || this.socket.readyState !== WebSocket.OPEN) {
          return;
        }
        this.socket.send(
          JSON.stringify({
            event: 'pusher:subscribe',
            data: { auth, channel: target.channel },
          }),
        );
        this.subscribedChannels.add(target.channel);
      } catch (error) {
        if (gen !== this.generation) return;
        if (error instanceof ContractApiError && (error.status === 401 || error.status === 403)) {
          this.onStatus('denied', `Channel denied: ${target.channel}`);
          this.recovery ??= Promise.resolve().then(() => this.onRecovery(gen, false));
        } else {
          this.reconnecting = true;
          this.onStatus('stale_reconnect', 'Channel authorization unavailable. Retrying.');
          this.scheduleReconnect(gen);
        }
      }
    }));
    if (gen === this.generation && desired.every(({ channel }) => this.acknowledgedChannels.has(channel))) {
      this.finishSubscriptions();
    }
  }
}
