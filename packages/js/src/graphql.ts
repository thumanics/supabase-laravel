import { GraphQLRequestError } from './errors.js';
import { Transport } from './http.js';

export interface GraphQLErrorItem {
  message: string;
  path?: Array<string | number>;
  locations?: Array<{ line: number; column: number }>;
  extensions?: Record<string, unknown>;
}

export interface GraphQLResponse<T> {
  data: T | null;
  /** Errors of the GraphQL response (the request itself succeeded), if any. */
  errors: GraphQLErrorItem[] | null;
  /** The HTTP failure, or the first GraphQL error when no data came back. */
  error: GraphQLRequestError | null;
}

export interface GraphQLOptions {
  operationName?: string;
  signal?: AbortSignal;
}

/** `client.graphql(query, variables)` against POST /graphql/v1. */
export class GraphQLClient {
  constructor(
    private readonly url: string,
    private readonly transport: Transport<GraphQLRequestError>
  ) {}

  async query<T = Record<string, unknown>>(query: string, variables: Record<string, unknown> = {}, options: GraphQLOptions = {}): Promise<GraphQLResponse<T>> {
    try {
      const body = await this.transport.json<{ data?: T | null; errors?: GraphQLErrorItem[] }>(this.url, {
        method: 'POST',
        json: { query, variables, operationName: options.operationName },
        signal: options.signal
      });
      const errors = body?.errors?.length ? body.errors : null;
      const data = body?.data ?? null;
      const error = errors && data === null ? new GraphQLRequestError(errors[0].message, 200, 'graphql_error', null, errors) : null;
      return { data, errors, error };
    } catch (cause) {
      const error = cause instanceof GraphQLRequestError ? cause : new GraphQLRequestError(String(cause), 0, 'network_error');
      return { data: null, errors: null, error };
    }
  }
}
