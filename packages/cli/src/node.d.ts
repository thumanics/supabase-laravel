// The few Node.js APIs the CLI uses, declared here so that the package needs
// no dependency at all (not even @types/node) to compile.

declare module 'node:fs' {
  export function existsSync(path: string): boolean;
  export function lstatSync(path: string): { isSymbolicLink(): boolean; isDirectory(): boolean };
  export function mkdirSync(path: string, options?: { recursive?: boolean; mode?: number }): string | undefined;
  export function readFileSync(path: string, encoding: 'utf8'): string;
  export function writeFileSync(path: string, data: string, options?: { mode?: number; encoding?: 'utf8' }): void;
  export function chmodSync(path: string, mode: number): void;
  export function rmSync(path: string, options?: { force?: boolean; recursive?: boolean }): void;
  export function readdirSync(path: string, options: { withFileTypes: true }): Array<{ name: string; isDirectory(): boolean; isFile(): boolean }>;
}

declare module 'node:path' {
  export function join(...parts: string[]): string;
  export function resolve(...parts: string[]): string;
  export function dirname(path: string): string;
  export function isAbsolute(path: string): boolean;
  export const sep: string;
}

declare module 'node:os' {
  export function homedir(): string;
}

declare module 'node:readline' {
  export interface Interface {
    question(query: string, callback: (answer: string) => void): void;
    close(): void;
  }
  export function createInterface(options: { input: unknown; output: unknown; terminal?: boolean }): Interface;
}

declare const process: {
  argv: string[];
  env: Record<string, string | undefined>;
  platform: string;
  exitCode?: number;
  cwd(): string;
  stdin: {
    isTTY?: boolean;
    setEncoding(encoding: string): void;
    on(event: 'data', listener: (chunk: string) => void): void;
    on(event: 'end' | 'error', listener: () => void): void;
  };
  stdout: { isTTY?: boolean; write(text: string): boolean };
  stderr: { write(text: string): boolean };
};
