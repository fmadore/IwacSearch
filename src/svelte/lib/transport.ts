import type { IwacSearchResponse } from './types';

/**
 * HTTP + response-envelope plumbing for the Typesense client — extracted
 * from TypesenseClient so every method shares ONE fetch wrapper, one error
 * formatter, and one response validator instead of five hand-rolled copies.
 */

/**
 * Per-search error envelope Typesense embeds inside multi_search results.
 *
 * `multi_search` always returns HTTP 200 even when individual searches
 * fail — so a 422 ("Could not find a field named X" / bad filter syntax /
 * missing collection) shows up as `{code: 422, error: "..."}` inside
 * `results[i]` rather than as a non-2xx HTTP status.
 */
export interface TypesensePerSearchError {
  code: number;
  error: string;
}

/** The standard multi_search response wrapper (non-union mode). */
export interface MultiSearchEnvelope {
  results: Array<IwacSearchResponse | TypesensePerSearchError>;
}

/** A non-2xx HTTP response, with its status kept for auth-refresh decisions. */
export class HttpError extends Error {
  constructor(
    message: string,
    readonly status: number,
  ) {
    super(message);
  }
}

/**
 * Most searches one multi_search request may carry. The public scoped key
 * embeds the same number as `limit_multi_searches`
 * (TypesenseSearchKeyProvider::MAX_MULTI_SEARCHES — check-schema-drift.js
 * keeps them equal), so a larger request would fail on the server; failing
 * here names the caller instead.
 */
export const MULTI_SEARCH_LIMIT = 10;

const REQUEST_TIMEOUT_MS = 15000;

/**
 * One signal for "superseded" and "took too long". Written by hand rather
 * than with AbortSignal.any/timeout: a browser without `any` (Safari before
 * 17.4, Firefox before 124) threw on every request that carries a signal,
 * which is every search. `done` clears the timer and the listener.
 */
function withDeadline(signal: AbortSignal | undefined): { signal: AbortSignal; done: () => void } {
  const controller = new AbortController();
  const supersede = (): void => controller.abort(signal?.reason);
  const timer = setTimeout(
    () => controller.abort(new DOMException('The request timed out.', 'TimeoutError')),
    REQUEST_TIMEOUT_MS,
  );
  if (signal?.aborted) supersede();
  else signal?.addEventListener('abort', supersede, { once: true });
  return {
    signal: controller.signal,
    done: () => {
      clearTimeout(timer);
      signal?.removeEventListener('abort', supersede);
    },
  };
}

/**
 * POST a JSON body and parse the JSON response, throwing a formatted error
 * on a non-2xx status. `signal` aborts superseded requests (fast typing) —
 * see isAbortError() for how callers distinguish that from a real failure.
 */
export async function postJson<T>(
  url: string,
  apiKey: string,
  body: unknown,
  label: string,
  signal?: AbortSignal,
): Promise<T> {
  const searches = (body as { searches?: unknown } | null)?.searches;
  if (Array.isArray(searches) && searches.length > MULTI_SEARCH_LIMIT) {
    throw new Error(
      `${label}: ${searches.length} searches exceed the per-request limit of ${MULTI_SEARCH_LIMIT}`,
    );
  }
  const deadline = withDeadline(signal);
  try {
    const res = await fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-TYPESENSE-API-KEY': apiKey,
      },
      body: JSON.stringify(body),
      signal: deadline.signal,
    });
    if (!res.ok) {
      throw new HttpError(await formatHttpError(label, res), res.status);
    }
    return (await res.json()) as T;
  } finally {
    deadline.done();
  }
}

/**
 * One "latest request wins" channel.
 *
 * Every keystroke-driven call needs the same three lines — abort the
 * predecessor, make a fresh controller, hand out its signal — once per
 * channel (search, suggest, histogram, union), so they live here instead of
 * four times over. Callers swallow the resulting AbortError via
 * {@link isAbortError}.
 */
export class AbortSlot {
  private current: AbortController | null = null;

  /** Abort whatever is in flight on this channel and open a new one. */
  next(): AbortSignal {
    this.current?.abort();
    this.current = new AbortController();
    return this.current.signal;
  }
}

/** Suppress stale completion callbacks, including after map-view cleanup. */
export class SeqGuard {
  private seq = 0;

  start(): number {
    return ++this.seq;
  }

  isStale(ticket: number): boolean {
    return ticket !== this.seq;
  }
}

/**
 * True when an exception is the DOMException a superseded (aborted) fetch
 * rejects with. Callers MUST swallow these silently — an aborted request
 * means "a newer one is in flight", never "show the error state".
 */
export function isAbortError(e: unknown): boolean {
  return e instanceof DOMException && e.name === 'AbortError';
}

/** The per-search error envelope of one result, or null if it succeeded. */
export function perSearchError(
  result: IwacSearchResponse | TypesensePerSearchError | undefined,
): TypesensePerSearchError | null {
  if (result && 'error' in result && typeof result.error === 'string') {
    return result as TypesensePerSearchError;
  }
  return null;
}

/**
 * Surface per-search errors as thrown errors so the existing error UI
 * catches them. Returning the raw envelope to callers would let
 * `response.hits.length` blow up downstream when ResultsList /
 * SuggestDropdown try to render hits that aren't there.
 *
 * Two failure modes detected:
 *   1. The server reported an error inside the result envelope
 *      (`{code, error}`) — surface its message verbatim.
 *   2. The result is shaped like a success but lacks `hits` — defensive
 *      catch-all for unexpected response shapes that would otherwise
 *      trigger an opaque undefined-property crash on render.
 */
export function validateSearchResult(
  label: string,
  result: IwacSearchResponse | TypesensePerSearchError | undefined,
): IwacSearchResponse {
  if (!result) {
    throw new Error(`${label} response missing results[0]`);
  }
  const err = perSearchError(result);
  if (err) {
    throw new Error(`${label} HTTP ${err.code ?? ''}: ${err.error}`);
  }
  if (!Array.isArray((result as IwacSearchResponse).hits)) {
    throw new Error(`${label} response missing hits[]`);
  }
  return result as IwacSearchResponse;
}

/**
 * Build a useful error string for an HTTP failure on one of our JSON
 * endpoints. Tries hard to surface server-emitted detail:
 *
 *   1. If the body is JSON with our `{error, message, detail}` envelope,
 *      use `${message} — ${detail}` so the user sees the *root* cause
 *      (e.g. "Failed to bootstrap … ← caused by: Connection refused")
 *      not just the wrapper.
 *   2. If the body is JSON without our envelope (e.g. a Typesense error),
 *      fall back to the most informative-looking field.
 *   3. Otherwise (HTML error page, plain text), include the body raw —
 *      capped at 1024 chars so a multi-megabyte HTML 500 doesn't fill
 *      the user's console.
 */
export async function formatHttpError(label: string, res: Response): Promise<string> {
  let raw: string;
  try {
    raw = await res.text();
  } catch {
    return `${label} HTTP ${res.status}: <unreadable body>`;
  }

  try {
    const body: unknown = JSON.parse(raw);
    if (body && typeof body === 'object') {
      const obj = body as Record<string, unknown>;
      const message = typeof obj.message === 'string' ? obj.message : undefined;
      const detail = typeof obj.detail === 'string' ? obj.detail : undefined;
      if (message && detail) {
        return `${label} HTTP ${res.status}: ${message} — ${detail}`;
      }
      if (message) {
        return `${label} HTTP ${res.status}: ${message}`;
      }
      // typesense-style errors put the message under `error`.
      if (typeof obj.error === 'string') {
        return `${label} HTTP ${res.status}: ${obj.error}`;
      }
    }
  } catch {
    // Not JSON — fall through to the raw-text branch.
  }

  return `${label} HTTP ${res.status}: ${raw.slice(0, 1024)}`;
}
