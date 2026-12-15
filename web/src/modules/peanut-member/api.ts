import axios from 'axios';

export interface MemberTagRecord {
  id: number;
  name: string;
  remark: string;
}

export interface AccountLogRecord {
  account: string;
  nickname: string;
  sn: string;
  avatar: string;
  mobile: string;
  action: 1 | 2;
  change_amount: string;
  left_amount: string;
  change_type: number;
  change_type_desc: string;
  source_sn: string;
  create_time: string;
}

export interface AccountLogParams {
  user_info?: string;
  change_type?: string | number;
  start_time?: string;
  end_time?: string;
  page_no?: number;
  page_size?: number;
}

export interface AccountLogListRes {
  lists: AccountLogRecord[];
  count: number;
  pageNo: number;
  pageSize: number;
}

export type AccountLogChangeTypeMap = Record<string, string>;

export interface MemberRecord {
  id: number;
  sn: string;
  account: string;
  nickname: string;
  avatar: string;
  mobile: string;
  email: string;
  real_name: string;
  sex: string;
  sex_value: number;
  channel: string;
  channel_value: number;
  birthday: string | null;
  status: number;
  is_disable: number;
  balance: number;
  user_money: number;
  total_recharge_amount: number;
  points: number;
  create_time: string;
  update_time: string;
  login_time: string;
  login_ip: string;
  tags?: MemberTagRecord[];
  tag_ids?: number[];
}

export interface MemberDetail {
  id: number;
  sn: string;
  account: string;
  nickname: string;
  avatar: string;
  real_name: string;
  sex: 0 | 1 | 2;
  status?: number;
  mobile: string;
  create_time: string;
  login_time: string;
  channel: string;
  user_money: number;
  balance: number;
  audit_history?: {
    id: string;
    occurred_at: string;
    actor_member_id?: number | null;
    actor_name?: string | null;
    before: Record<string, unknown>;
    after: Record<string, unknown>;
  }[];
}

export type MemberEditableField = 'account' | 'sex' | 'mobile' | 'real_name';

export interface MemberForm {
  id?: number;
  nickname?: string;
  avatar?: string;
  mobile?: string;
  email?: string;
  sex?: number;
  birthday?: string | null;
  status?: number;
  tag_ids?: number[];
}
export interface MemberTagForm {
  id?: number;
  name: string;
  remark?: string | null;
}

export interface MemberListParams {
  keyword?: string;
  channel?: number | '';
  create_time_start?: string;
  create_time_end?: string;
  status?: string;
  page_no?: number;
  page_size?: number;
  export?: 1 | 2;
  page_type?: 0 | 1;
  page_start?: number;
  page_end?: number;
  file_name?: string;
}

export interface MemberListResult {
  lists: MemberRecord[];
  count: number;
  pageNo: number;
  pageSize: number;
}

export interface MemberExportInfo {
  count: number;
  page_size: number;
  sum_page: number;
  max_page: number;
  all_max_size: number;
  page_start: number;
  page_end: number;
  file_name: string;
}

export interface MemberExportResult {
  url: string;
  file_name: string;
}

export function getMemberList(params?: MemberListParams, signal?: AbortSignal) {
  return axios.get<MemberListResult>('/adminapi/v1/member/member/lists', {
    params,
    signal,
  });
}

export function getMemberExportInfo(
  params: MemberListParams,
  signal?: AbortSignal
) {
  return axios.get<MemberExportInfo>('/adminapi/v1/member/member/lists', {
    params: { ...params, export: 1 },
    signal,
  });
}

export function exportMembers(params: MemberListParams, signal?: AbortSignal) {
  return axios.get<MemberExportResult>('/adminapi/v1/member/member/lists', {
    params: { ...params, export: 2 },
    signal,
  });
}

export function getMemberDetail(id: number, signal?: AbortSignal) {
  return axios.get<MemberDetail>('/adminapi/v1/member/member/detail', {
    params: { id },
    signal,
  });
}

export function addMember(data: MemberForm) {
  return axios.post('/adminapi/v1/member/member/add', data);
}

export function updateMemberField(data: {
  id: number;
  field: MemberEditableField;
  value: string | number;
}) {
  return axios.post('/adminapi/v1/member/member/edit', data);
}

export function updateMemberStatus(id: number, status: number) {
  return axios.post('/adminapi/v1/member/member/update-status', { id, status });
}

export function adjustMemberMoney(
  data: {
    user_id: number;
    action: 1 | 2;
    num: number;
    remark?: string;
  },
  idempotencyKey = crypto.randomUUID()
) {
  return axios.post('/adminapi/v1/member/member/adjust-money', data, {
    headers: { 'Idempotency-Key': idempotencyKey },
  });
}

// 标签
export function getMemberTagList(signal?: AbortSignal) {
  return axios.get<MemberTagRecord[]>('/adminapi/v1/member/member-tag/lists', {
    signal,
  });
}

export function getMemberTagPage(
  params: { name: string; page_no: number; page_size: number },
  signal?: AbortSignal
) {
  return axios.get<{
    lists: MemberTagRecord[];
    count: number;
    pageNo: number;
    pageSize: number;
  }>('/adminapi/v1/member/member-tag/lists', { params, signal });
}

export function addMemberTag(data: MemberTagForm, signal?: AbortSignal) {
  return axios.post('/adminapi/v1/member/member-tag/add', data, { signal });
}

export function editMemberTag(data: MemberTagForm, signal?: AbortSignal) {
  return axios.post('/adminapi/v1/member/member-tag/edit', data, { signal });
}

export function deleteMemberTag(id: number, signal?: AbortSignal) {
  return axios.post('/adminapi/v1/member/member-tag/delete', { id }, { signal });
}

export function getAccountLogList(params: AccountLogParams, signal?: AbortSignal) {
  return axios.get<AccountLogListRes>(
    '/adminapi/v1/member/account-log/lists',
    {
      params,
      signal,
    }
  );
}

export function getUmChangeType(signal?: AbortSignal) {
  return axios.get<AccountLogChangeTypeMap>(
    '/adminapi/v1/member/account-log/get-um-change-type',
    { signal }
  );
}
