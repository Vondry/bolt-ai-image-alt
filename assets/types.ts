export type FallbackMode = 'empty' | 'english';

export interface FieldMeta {
    type: string;
    localized: boolean;
}

export interface BatchContentType {
    slug: string;
    name: string;
}

export interface BatchConfig {
    missingUrl: string;
    saveUrl: string;
    /** Answers with a fresh CSRF token, after the user has logged in again. */
    tokenUrl: string;
    csrfToken: string;
    /** Longest text the server accepts. */
    maxAltLength: number;
    contentTypes: BatchContentType[];
}

/** JSON rendered by the PHP side into `#ai-alt-config`. */
export interface AiAltConfig {
    enabled: boolean;
    autoOnUpload: boolean;
    prewarmModel: boolean;
    model: string;
    /** Commit of the model's repository; `main` when omitted. */
    modelRevision?: string;
    task: string;
    modelHost: string;
    thumbnail: string;
    /** Limit for the default `task`. */
    maxLength: number;
    /** Limit per task; see `lengthFor()`. */
    maxLengths?: Record<string, number>;
    fallbackWithoutTranslator: FallbackMode;
    contentType?: string;
    defaultLocale: string | null;
    fieldMeta: Record<string, FieldMeta>;
    assetBase: string;
    /** Bolt's base path, `''` or e.g. `/cms`. */
    basePath?: string;
    /** Base URL of Bolt's thumbnail route; `/thumbs` unless Bolt runs in a subdirectory. */
    thumbsBase?: string;
    assetVersion?: string;
    uiLocale: string;
    batch?: BatchConfig;
}

export type Device = 'webgpu' | 'wasm';

/** Main thread → worker. */
export type WorkerRequest =
    | {
          type: 'init';
          model: string;
          revision?: string;
          modelHost: string;
          ortBase: string;
          /** Skip WebGPU: set when a previous worker failed on it. */
          forceWasm?: boolean;
      }
    | { type: 'caption'; id: number; url: string; task: string };

/** Worker → main thread. */
export type WorkerResponse =
    | { type: 'progress'; loaded: number; total: number }
    | { type: 'ready'; device: Device }
    | { type: 'result'; id: number; text: string; ms: number }
    | { type: 'error'; id: number | null; message: string; code?: CaptionErrorCode };

/**
 * - `too-small`, `not-found`, `fetch-failed`: a problem with this one image; the worker stays usable.
 * - `model-failed`: inference failed; the worker must be replaced.
 * - `load-failed`: the model could not be loaded, so no other image will work either.
 * - `webgpu-failed`: the model could not be loaded on WebGPU; retry in a fresh worker on WASM.
 */
export type CaptionErrorCode = 'too-small' | 'not-found' | 'fetch-failed' | 'model-failed' | 'load-failed' | 'webgpu-failed';
