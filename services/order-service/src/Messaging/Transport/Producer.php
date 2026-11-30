<?php

declare(strict_types=1);

namespace Messaging\Transport;

interface Producer
{
    /**
     * Publishes the batch in order and waits for broker acknowledgements.
     *
     * @param  list<OutboundMessage>  $messages
     */
    public function send(array $messages): DeliveryReport;
}
