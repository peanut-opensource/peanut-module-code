import { http } from '@/utils/request';

export interface RegisterParams {
  account: string;
  password: string;
  password_confirm: string;
}

export interface LoginParams {
  account: string;
  password: string;
}

export interface LoginResult {
  token: string;
  id: number;
  sn: string;
  nickname: string;
  avatar: string;
  mobile: string;
}

/** POST api/v1/member/member-login/register */
export function register(data: RegisterParams) {
  return http.post<void>('api/v1/member/member-login/register', { ...data }, false);
}

/** POST api/v1/member/member-login/account */
export function loginByAccount(data: LoginParams) {
  return http.post<LoginResult>('api/v1/member/member-login/account', { ...data }, false);
}

/** POST api/v1/member/member-login/logout */
export function logout() {
  return http.post('api/v1/member/member-login/logout');
}
