<?php

namespace App\Serializer;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

class DebugSerializer implements SerializerInterface
{
    private $decorated;
    private $logger;

    public function __construct(SerializerInterface $decorated, LoggerInterface $logger)
    {
        $this->decorated = $decorated;
        $this->logger = $logger;
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $envelope = $this->decorated->decode($encodedEnvelope);
        
        // Log para debugging
        $this->logStamps($envelope, 'DECODE');
        
        return $envelope;
    }

    public function encode(Envelope $envelope): array
    {
        // Log para debugging
        $this->logStamps($envelope, 'ENCODE');
        
        return $this->decorated->encode($envelope);
    }

    private function logStamps(Envelope $envelope, string $operation): void
    {
        $redeliveryStamps = $envelope->all(RedeliveryStamp::class);
        $delayStamps = $envelope->all(DelayStamp::class);
        $receivedStamps = $envelope->all(ReceivedStamp::class);
        $sentStamps = $envelope->all(SentStamp::class);
        
        $retryCount = count($redeliveryStamps);
        $delays = array_map(function(DelayStamp $stamp) {
            return $stamp->getDelay();
        }, $delayStamps);
        
        $message = get_class($envelope->getMessage());
        
        // Inspeccionar todos los stamps para ver qué está causando el routing
        $allStamps = [];
        foreach ($envelope->all() as $stampClass => $stamps) {
            $allStamps[$stampClass] = count($stamps);
        }
        
        // Información de transporte
        $transportInfo = [];
        if (!empty($receivedStamps)) {
            /** @var ReceivedStamp $lastReceived */
            $lastReceived = end($receivedStamps);
            $transportInfo['received_from'] = $lastReceived->getTransportName();
            $transportInfo['received_count'] = count($receivedStamps);
        }
        
        if (!empty($sentStamps)) {
            $transportInfo['sent_count'] = count($sentStamps);
            foreach ($sentStamps as $i => $stamp) {
                /** @var SentStamp $stamp */
                $transportInfo['sent_' . $i] = $stamp->getSenderClass();
            }
        }
        
        $context = [
            'operation' => $operation,
            'message_class' => $message,
            'retry_count' => $retryCount,
            'delays' => $delays,
            'transport_info' => $transportInfo,
            'all_stamps' => $allStamps,
        ];
        
        $logMessage = '';
        if ($retryCount > 0) {
            if ($operation === 'ENCODE') {
                $logMessage = "⚠️ RETRY #{$retryCount} - REPUBLISHING to exchange (Symfony 6+ uses default exchange for DLX to avoid fanout propagation)";
            } else {
                $logMessage = "⚠️ RETRY #{$retryCount} - RECEIVED from queue";
            }
            $this->logger->warning($logMessage, $context);
        } else {
            if ($operation === 'ENCODE') {
                $logMessage = "✓ ORIGINAL message - SENDING to exchange";
            } else {
                $logMessage = "✓ ORIGINAL message - RECEIVED from queue";
            }
            $this->logger->info($logMessage, $context);
        }
    }
}
