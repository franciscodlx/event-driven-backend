import type { MessageHandler } from './types.js';

export class HandlerMap {
  private readonly handlers = new Map<string, MessageHandler>();

  register(messageType: string, handler: MessageHandler): this {
    if (this.handlers.has(messageType)) throw new Error(`A handler for "${messageType}" is already registered`);
    this.handlers.set(messageType, handler);
    return this;
  }

  find(messageType: string): MessageHandler | undefined {
    return this.handlers.get(messageType);
  }
}
