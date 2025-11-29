<?php

namespace App\MessageHandler;

use App\Message\SimpleMessage;
use Symfony\Component\Messenger\Handler\MessageHandlerInterface;

class SimpleMessageHandler implements MessageHandlerInterface
{
    public function __invoke(SimpleMessage $message)
    {
        throw new \Exception("Simulated processing error");
        echo sprintf(
            "[%s] Processing message: %s\n",
            $message->getTimestamp()->format('Y-m-d H:i:s'),
            $message->getContent()
        );

        // Aquí va la lógica de procesamiento del mensaje
        // Por ejemplo: guardar en base de datos, enviar email, etc.
        return true;
    }
}
