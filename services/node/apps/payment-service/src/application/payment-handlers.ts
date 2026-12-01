import {
  parsePayload,
  type Logger,
  type Clock,
  type IdGenerator,
  type Message,
  type MessageFactory,
  type MessageHandler,
  type Queryable,
  type UnitOfWork,
} from '@edb/messaging';
import { Payment } from '../domain/payment.js';
import type { PaymentGateway, PaymentRepository } from '../domain/ports.js';
import { MessageTypes, ProcessPaymentPayload, RefundPaymentPayload, Topics } from './contract.js';

export interface PaymentHandlerDeps {
  gateway: PaymentGateway;
  repository: (db: Queryable) => PaymentRepository;
  messages: MessageFactory;
  ids: IdGenerator;
  clock: Clock;
  logger: Logger;
}

/** Reply event describing the current state of a payment. */
function outcomeOf(payment: Payment, messages: MessageFactory, causedBy: Message): Message<object> {
  const { id, orderId, amountCents, currency, status, failureReason } = payment.snapshot();
  switch (status) {
    case 'COMPLETED':
      return messages.create(
        MessageTypes.paymentCompleted,
        orderId,
        { orderId, paymentId: id, amountCents, currency },
        causedBy,
      );
    case 'DECLINED':
      return messages.create(
        MessageTypes.paymentFailed,
        orderId,
        { orderId, reason: failureReason ?? 'declined' },
        causedBy,
      );
    case 'REFUNDED':
      return messages.create(MessageTypes.paymentRefunded, orderId, { orderId, paymentId: id }, causedBy);
  }
}

/**
 * Charges the customer once per order. Besides the inbox (same message twice), the unique
 * order_id + gateway idempotency key protect against *different* messages asking for the same
 * charge (e.g. a re-sent command): the existing result is simply re-announced.
 */
export class ProcessPaymentHandler implements MessageHandler {
  constructor(private readonly deps: PaymentHandlerDeps) {}

  async handle(message: Message, uow: UnitOfWork): Promise<void> {
    const command = parsePayload(ProcessPaymentPayload, message);
    const payments = this.deps.repository(uow.db);

    let payment = await payments.findByOrderId(command.orderId, { forUpdate: true });
    if (payment) {
      this.deps.logger.info(
        { orderId: command.orderId, status: payment.status },
        'Payment already exists; re-announcing result',
      );
    } else {
      payment = await this.charge(command);
      await payments.insert(payment);
    }
    await uow.outbox.add(Topics.paymentEvents, outcomeOf(payment, this.deps.messages, message));
  }

  private async charge(command: ProcessPaymentPayload): Promise<Payment> {
    const result = await this.deps.gateway.charge({
      idempotencyKey: `charge:${command.orderId}`,
      customerId: command.customerId,
      amountCents: command.amount.cents,
      currency: command.amount.currency,
    });
    const base = {
      id: this.deps.ids.generate(),
      orderId: command.orderId,
      customerId: command.customerId,
      amountCents: command.amount.cents,
      currency: command.amount.currency,
      now: this.deps.clock.now(),
    };
    return result.status === 'approved'
      ? Payment.approved({ ...base, transactionId: result.transactionId })
      : Payment.declined({ ...base, reason: result.reason });
  }
}

/** Compensation for a payment that succeeded after the order was given up. Idempotent. */
export class RefundPaymentHandler implements MessageHandler {
  constructor(private readonly deps: PaymentHandlerDeps) {}

  async handle(message: Message, uow: UnitOfWork): Promise<void> {
    const command = parsePayload(RefundPaymentPayload, message);
    const payments = this.deps.repository(uow.db);
    const payment = await payments.findByOrderId(command.orderId, { forUpdate: true });

    if (!payment?.isRefundable) {
      this.deps.logger.info({ orderId: command.orderId, status: payment?.status ?? 'NONE' }, 'Nothing to refund');
      if (payment?.status === 'REFUNDED')
        await uow.outbox.add(Topics.paymentEvents, outcomeOf(payment, this.deps.messages, message));
      return;
    }

    const { transactionId, amountCents } = payment.snapshot();
    await this.deps.gateway.refund({
      idempotencyKey: `refund:${command.orderId}`,
      transactionId: transactionId ?? '',
      amountCents,
    });
    payment.refund(this.deps.clock.now());
    await payments.update(payment);
    await uow.outbox.add(Topics.paymentEvents, outcomeOf(payment, this.deps.messages, message));
  }
}
