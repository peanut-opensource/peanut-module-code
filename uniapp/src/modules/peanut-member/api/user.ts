import { http } from '@/utils/request';

export interface UserCenter {
  id: number;
  sn: string;
  nickname: string;
  avatar: string;
  mobile: string;
  balance: string;
  points: number;
  create_time: string;
  collect_num: number;
}

export interface UserInfo {
  id: number;
  sn: string;
  account: string;
  nickname: string;
  avatar: string;
  sex: number;
  birthday: string;
  mobile: string;
  email: string;
  balance: string;
  points: number;
  create_time: string;
  has_password: boolean;
}

export interface SetInfoParams {
  field: 'nickname' | 'avatar' | 'sex' | 'birthday' | 'email';
  value: string | number;
}

export interface ChangePasswordParams {
  old_password: string;
  new_password: string;
  new_password_confirm: string;
}

export interface BindMobileParams {
  mobile: string;
}

/** GET api/v1/member/member-self/center */
export function getUserCenter() {
  return http.get<UserCenter>('api/v1/member/member-self/center');
}

/** GET api/v1/member/member-self/info */
export function getUserInfo() {
  return http.get<UserInfo>('api/v1/member/member-self/info');
}

/** POST api/v1/member/member-self/set-info */
export function setUserInfo(data: SetInfoParams) {
  return http.post('api/v1/member/member-self/set-info', { field: data.field, value: data.value });
}

/** POST api/v1/member/member-self/change-password */
export function changePassword(data: ChangePasswordParams) {
  return http.post('api/v1/member/member-self/change-password', { ...data });
}

/** POST api/v1/member/member-self/bind-mobile */
export function bindMobile(data: BindMobileParams) {
  return http.post('api/v1/member/member-self/bind-mobile', { ...data });
}
