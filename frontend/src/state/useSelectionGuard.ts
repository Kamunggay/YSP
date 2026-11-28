import { useCallback, useLayoutEffect, useRef } from 'react';

export function useSelectionGuard() {
  const generation = useRef(0);
  const invalidate = useCallback(() => { generation.current += 1; }, []);
  useLayoutEffect(() => invalidate, [invalidate]);

  const capture = useCallback(() => {
    const started = generation.current;
    return () => started === generation.current;
  }, []);
  return { capture, invalidate };
}
