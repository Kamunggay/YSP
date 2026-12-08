import { useCallback, useLayoutEffect, useState } from 'react';
import { createSelectionGuardController } from '../workspaces/stage4CloseoutHelpers.ts';

export { createSelectionGuardController };

export function useSelectionGuard() {
  const [guard] = useState(() => createSelectionGuardController());
  const invalidate = useCallback(() => {
    guard.invalidate();
  }, [guard]);
  useLayoutEffect(() => invalidate, [invalidate]);

  const capture = useCallback(() => guard.capture(), [guard]);
  return { capture, invalidate };
}
