export interface OutboundMessage {
  readonly id: string;
  readonly topic: string;
  readonly key: string | null;
  readonly value: string;
  readonly headers: Readonly<Record<string, string>>;
}

/** Message id → failure reason. Messages absent from the map were acknowledged by the broker. */
export type DeliveryFailures = Map<string, string>;

export interface Producer {
  /** Publishes in order and resolves once every message is acknowledged or has failed. */
  send(messages: readonly OutboundMessage[]): Promise<DeliveryFailures>;
}
