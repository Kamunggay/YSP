import { useCallback } from 'react';
import type { MouseEvent, ReactNode } from 'react';
import { Monitor, Moon, Sun, Volume2, VolumeX, X } from 'lucide-react';
import { HalftoneWaveCanvas } from './HalftoneWaveCanvas.tsx';
import { AlertToneIcon } from './AppIcons.tsx';
import type { ToastState } from './batcaveToast.ts';
import {
  handleGuardedHover,
  persistSoundsEnabled,
  playApplePay,
  playClickPen,
} from '../theme/batcaveAudio.ts';
import { useBatCaveTheme, type ThemePreference } from '../theme/batcaveTheme.ts';

interface BatCaveShellProps {
  soundEnabled: boolean;
  onToggleSound: (next: boolean) => void;
  toast: ToastState | null;
  toastExiting: boolean;
  onDismissToast: () => void;
  children: ReactNode;
}

export function BatCaveShell({
  soundEnabled,
  onToggleSound,
  toast,
  toastExiting,
  onDismissToast,
  children,
}: BatCaveShellProps) {
  const { preference, resolvedTheme, setThemeWithTransition } = useBatCaveTheme();

  const handleThemeSelect = useCallback(
    (nextTheme: ThemePreference, e: MouseEvent<HTMLButtonElement>) => {
      playClickPen(soundEnabled);
      setThemeWithTransition(nextTheme, e);
    },
    [soundEnabled, setThemeWithTransition],
  );

  function handleSoundToggle() {
    const next = !soundEnabled;
    onToggleSound(next);
    persistSoundsEnabled(next);
    playApplePay(true, true);
  }

  return (
    <>
      <div aria-hidden="true" className="backdrop-halftone-container has-canvas">
        <div className="stitch-flare-layer">
          <div className="stitch-flare stitch-flare-left" />
          <div className="stitch-flare stitch-flare-right" />
          <div className="stitch-flare stitch-flare-ambient" />
        </div>
        <HalftoneWaveCanvas theme={resolvedTheme} />
        <div className="halftone halftone-wide mask-tr" />
        <div className="halftone mask-bl" />
      </div>

      <header id="app-header" onPointerEnter={(e) => handleGuardedHover(e, soundEnabled)}>
        <div className="header-inner">
          <div className="brand-group" aria-label="Youth Service Philippines x 3 of Clubs">
            <img
              src="/assets/kamunggay/ysp-logo.png"
              alt="Youth Service Philippines Cebu"
              className="brand-ysp-mark"
              draggable={false}
            />
            <span className="brand-collab-x" aria-hidden="true">
              <X size={11} strokeWidth={2} />
            </span>
            <img
              src="/assets/kamunggay/3-of-clubs.png"
              alt="3 of Clubs"
              className="brand-clubs-mark"
              draggable={false}
            />
          </div>

          <div className="system-controls">
            <div className="theme-switch" role="radiogroup" aria-label="Color theme">
              <button
                type="button"
                className={`theme-opt ${preference === 'system' ? 'is-active' : ''}`}
                id="theme-system-btn"
                data-theme="system"
                role="radio"
                aria-checked={preference === 'system'}
                title="System theme"
                aria-label="System theme"
                onClick={(e) => handleThemeSelect('system', e)}
              >
                <Monitor size={15} strokeWidth={1.85} aria-hidden="true" />
              </button>
              <button
                type="button"
                className={`theme-opt ${preference === 'light' ? 'is-active' : ''}`}
                id="theme-light-btn"
                data-theme="light"
                role="radio"
                aria-checked={preference === 'light'}
                title="Light theme"
                aria-label="Light theme"
                onClick={(e) => handleThemeSelect('light', e)}
              >
                <Sun size={15} strokeWidth={1.85} aria-hidden="true" />
              </button>
              <button
                type="button"
                className={`theme-opt ${preference === 'dark' ? 'is-active' : ''}`}
                id="theme-dark-btn"
                data-theme="dark"
                role="radio"
                aria-checked={preference === 'dark'}
                title="Dark theme"
                aria-label="Dark theme"
                onClick={(e) => handleThemeSelect('dark', e)}
              >
                <Moon size={15} strokeWidth={1.85} aria-hidden="true" />
              </button>
            </div>

            <button
              type="button"
              className={`sound-toggle-btn ${soundEnabled ? 'is-active' : ''}`}
              id="sound-toggle-btn"
              data-sound-toggle
              aria-pressed={soundEnabled}
              aria-label={soundEnabled ? 'Disable interface sounds' : 'Enable interface sounds'}
              title={soundEnabled ? 'Sound On' : 'Sound Off'}
              onClick={handleSoundToggle}
            >
              {soundEnabled ? (
                <Volume2 size={15} strokeWidth={1.85} aria-hidden="true" />
              ) : (
                <VolumeX size={15} strokeWidth={1.85} aria-hidden="true" />
              )}
            </button>
          </div>
        </div>
      </header>

      {children}

      <div id="toast-container" aria-live="assertive" aria-atomic="true">
        {toast && (
          <div
            key={toast.id}
            className={`toast-pill toast-${toast.tone} ${toastExiting ? 'toast-exit' : ''}`}
            role={toast.tone === 'error' ? 'alert' : 'status'}
          >
            <span className={`toast-icon toast-icon-${toast.tone}`} aria-hidden="true">
              <AlertToneIcon tone={toast.tone} size={15} strokeWidth={2.1} />
            </span>
            <span className="toast-message">{toast.text}</span>
            <button
              type="button"
              className="toast-close"
              aria-label="Dismiss notification"
              onClick={() => {
                playClickPen(soundEnabled);
                onDismissToast();
              }}
            >
              <X size={12} strokeWidth={2.4} aria-hidden="true" />
            </button>
          </div>
        )}
      </div>
    </>
  );
}
