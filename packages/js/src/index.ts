export { createClient, SupabaseLaravelClient, DEFAULT_PATHS } from './client.js';
export type { ClientOptions, ClientPaths, TableName, TableRow, TableInsert, TableUpdate } from './client.js';

export { ApiError, AuthError, RestError, StorageError, RealtimeError, GraphQLRequestError, PaymentError, SyncError } from './errors.js';

export { AuthClient, AuthAdminApi, MemoryStorage } from './auth.js';
export { AuthMfaApi, AuthPasskeyApi } from './auth-mfa.js';
export { decodeJwt } from './jwt.js';
export type * from './auth-types.js';
export {
  isWebAuthnSupported,
  base64UrlToBuffer,
  bufferToBase64Url,
  toCreationOptions,
  toRequestOptions,
  credentialToJson,
  ceremonyFailure
} from './webauthn.js';
export type { CreationOptionsJson, RequestOptionsJson, CredentialJson, CeremonyFailure } from './webauthn.js';

export { RestQueryBuilder, RestFilterBuilder } from './rest.js';
export type { RestResponse, RestRequest, SelectOptions, UpsertOptions, RpcOptions } from './rest.js';
export { filterExpression, serializeParams, cleanSelect, orderTerm, quoteValue, formatList, parseContentRange } from './rest-query-string.js';
export type { FilterOperator, FilterValue, OrderOptions } from './rest-query-string.js';

export { StorageClient, StorageFileApi, DEFAULT_CHUNK_SIZE } from './storage.js';
export type * from './storage.js';

export { RealtimeClient, RealtimeChannel, DEFAULT_CHANNEL_NAMES } from './realtime/client.js';
export type * from './realtime/client.js';
export { PhoenixSocket, PhoenixChannel } from './realtime/phoenix.js';
export type { WebSocketLike, WebSocketConstructor, PhoenixMessage } from './realtime/phoenix.js';

export { GraphQLClient } from './graphql.js';
export type { GraphQLResponse, GraphQLErrorItem, GraphQLOptions } from './graphql.js';
export { PaymentsClient } from './payments.js';
export type { Payment, CreatePayment, CreatePaymentOptions, PaymentPage, PaymentResult } from './payments.js';
export { SyncClient } from './sync.js';
export { FunctionsClient, FunctionsError, FunctionsFetchError, FunctionsRelayError, FunctionsHttpError } from './functions.js';
export type { FunctionInvokeOptions, FunctionsResponse, FunctionMethod, FunctionBody } from './functions.js';
export type { SyncMutation, SyncResult } from './sync.js';

export type { FetchLike } from './http.js';
