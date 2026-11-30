/**
 * Deterministic failures (bad payload, unknown aggregate…). Retrying cannot fix them, so the
 * consumer parks the message in the dead-letter topic right away.
 */
export class NonRetryableError extends Error {
  override readonly name: string = 'NonRetryableError';
}

export class MalformedMessageError extends NonRetryableError {
  override readonly name = 'MalformedMessageError';
}

export class InvalidPayloadError extends NonRetryableError {
  override readonly name = 'InvalidPayloadError';
}

export const errorMessage = (error: unknown): string => (error instanceof Error ? error.message : String(error));
