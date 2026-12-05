/**
 * The server's own message from an axios error, so the cashier sees *why*
 * (e.g. "open the shift first", "not enough stock for …") instead of a
 * generic "Invalid data". Laravel validation errors come first, then the
 * response message; a bare 500 ("Server Error") falls back to `fallback`.
 */
export function serverMessage(error, fallback) {
  const data = error && error.response && error.response.data;
  if (data && typeof data === 'object') {
    if (data.errors && typeof data.errors === 'object') {
      const first = Object.values(data.errors)
        .flat()
        .find((m) => typeof m === 'string' && m.trim() !== '');
      if (first) return first;
    }
    if (typeof data.message === 'string' && data.message.trim() !== '' && !/^server error$/i.test(data.message.trim())) {
      return data.message;
    }
  }
  return fallback;
}
