export interface ParamsEmailVerify {
  id: string;
  hash: string;
  uuid: string;
  email: string;
  expires : string;
  signature: string;
}
