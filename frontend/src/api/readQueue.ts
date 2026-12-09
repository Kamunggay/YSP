export function createReadQueue() {
  const pending = new Map<string, { version: number; result: Promise<unknown> }>();

  return function read<T>(key: string, version: number, load: () => Promise<T>): Promise<T> {
    const previous = pending.get(key);
    if (previous?.version === version) {
      return previous.result as Promise<T>;
    }

    const result = (previous ? previous.result.then(load, load) : load()).finally(() => {
      if (pending.get(key)?.result === result) pending.delete(key);
    });
    pending.set(key, { version, result });
    return result;
  };
}
