import axios from 'axios';

const endpoint = '/adminapi/v1/ai/catalog';

export interface Entry {
  key: string;
  name: string;
  enabled: boolean;
}

export interface Provider extends Entry {
  origin: string;
  api_prefix: string;
  priority: number;
}

export interface Credential extends Entry {
  provider: string;
  models: string[];
  configured: boolean;
  subscription_account?: string;
}

export const capabilityLabels = {
  text: '文字生成',
  image: '图片生成',
  video: '视频生成',
};
export type Capability = keyof typeof capabilityLabels;
export const capabilities = Object.keys(capabilityLabels) as Capability[];

export interface AiModel extends Entry {
  provider: string;
  definition: string;
  remote_model: string;
  protocols: Partial<Record<Capability, string>>;
  supports_streaming?: boolean;
  priority: number;
  input_limit_chars: number;
  max_output_tokens: number;
}

export interface Definition extends Entry {
  author: string;
  capabilities: Capability[];
}

export interface ModelDefault extends Entry {
  key: Capability;
  provider: string;
  offering: string;
}

export interface Catalog {
  providers: Provider[];
  credentials: Credential[];
  models: AiModel[];
  authors: Entry[];
  definitions: Definition[];
  defaults: ModelDefault[];
  can_configure: boolean;
  subscription_accounts?: { key: string; name: string }[];
}

type SavePayload =
  | (Provider & {
      kind: 'provider';
      first_credential?: { secret?: string; subscription_account?: string };
    })
  | (Omit<Credential, 'configured'> & { kind: 'credential'; secret?: string })
  | (Omit<AiModel, 'supports_streaming'> & { kind: 'model' })
  | (Entry & { kind: 'author' })
  | (Definition & { kind: 'definition' })
  | (ModelDefault & { kind: 'default' });

export const getCatalog = () => axios.get<Catalog>(`${endpoint}/catalog`);
export const saveConfig = (payload: SavePayload) =>
  axios.post(`${endpoint}/save`, payload);

export interface RemoteModel {
  id: string;
  owner: string;
}

export const discoverModels = (provider: string, credential: string) =>
  axios.post<{ items: RemoteModel[] }>(`${endpoint}/discover`, {
    provider,
    credential,
  });

export interface GenerationRequest {
  capability: Capability;
  prompt: string;
  request_key: string;
  parameters?: { image_url: string };
  provider?: string;
  model?: string;
}

export interface GenerationResult {
  text?: string;
  image?: string;
  video?: string;
  mime_type?: string;
}

export const pngSource = (image: string) => `data:image/png;base64,${image}`;

export interface RequestStatus {
  task_id: number;
  job_key?: string;
  reconciling?: boolean;
  status: 'queued' | 'running' | 'succeeded' | 'failed' | 'unknown';
  result?: GenerationResult;
  original_prompt?: string;
  error?: string;
  provider_key: string;
  model_key: string;
}

export const generate = (payload: GenerationRequest, signal: AbortSignal) =>
  axios.post<{ task_id: number }>(`${endpoint}/generate`, payload, { signal });

export const requestStatus = (
  requestKey: string,
  signal: AbortSignal,
  view?: 'prompt'
) =>
  axios.get<RequestStatus>(`${endpoint}/request-status`, {
    params: { request_key: requestKey, view },
    signal,
  });

export interface TaskListItem
  extends Omit<RequestStatus, 'result' | 'original_prompt'> {
  request_key: string;
  capability: Capability;
  job_status: 'queued' | 'running' | 'succeeded' | 'dead' | 'cancelled' | null;
  attempt_count: number | null;
  can_run: boolean;
  prompt_preview: string | null;
  has_image: boolean;
  queue_expires_at: number | null;
}

export const listTasks = (page: number, signal: AbortSignal) =>
  axios.get<{ items: TaskListItem[]; total: number; page_size: number }>(
    `${endpoint}/tasks`,
    { params: { page }, signal }
  );

export const listThumbnails = (taskIds: number[], signal: AbortSignal) =>
  axios.get<{ items: { task_id: number; image: string }[] }>(
    `${endpoint}/task-thumbnails`,
    { params: { task_ids: taskIds.join(',') }, signal }
  );

export const runTask = (taskId: number, signal: AbortSignal) =>
  axios.post<{ accepted: boolean }>(
    `${endpoint}/run-task`,
    { task_id: taskId },
    { signal }
  );
