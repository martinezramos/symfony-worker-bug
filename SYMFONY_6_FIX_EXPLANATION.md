# ¿Cómo se solucionó el bug en Symfony 6.4?

## Resumen Ejecutivo

**El bug NO fue solucionado cambiando el uso de `ReceivedStamp::getTransportName()`**. 

Symfony 6.4 sigue utilizando el mismo enfoque:
1. Obtiene el nombre del transport del evento: `$event->getReceiverName()` (ej: "async")
2. Usa ese nombre para obtener el sender: `$this->getSenderForTransport($event->getReceiverName())`
3. Envía el mensaje de retry usando ese sender con la configuración original

**Entonces, ¿qué cambió?**

## La Solución Real: Cambios en el Transporte AMQP

### 1. Identificación de Retries con `AmqpStamp::isRetryAttempt()`

En Symfony 6.4, cuando se crea un retry, el `AmqpStamp` marca explícitamente que es un intento de retry:

```php
// vendor/symfony/amqp-messenger/Transport/AmqpStamp.php (línea ~54)
public static function createFromAmqpEnvelope(
    \AMQPEnvelope $amqpEnvelope, 
    ?self $previousStamp = null, 
    ?string $retryRoutingKey = null
): self {
    // ...
    if (null === $retryRoutingKey) {
        $stamp = new self($previousStamp->routingKey ?? $amqpEnvelope->getRoutingKey(), ...);
    } else {
        $stamp = new self($retryRoutingKey, ...);
        $stamp->isRetryAttempt = true;  // 🎯 MARCA COMO RETRY
    }
    return $stamp;
}
```

### 2. Routing Directo en Delay Queues de Retry

Cuando se publica un mensaje con delay en Symfony 6.4:

```php
// vendor/symfony/amqp-messenger/Transport/Connection.php (línea ~80)
private function publishWithDelay(string $body, array $headers, int $delay, ?AmqpStamp $amqpStamp = null): void
{
    $routingKey = $this->getRoutingKeyForMessage($amqpStamp);
    $isRetryAttempt = $amqpStamp ? $amqpStamp->isRetryAttempt() : false;  // 🎯 DETECTA SI ES RETRY

    $this->setupDelay($delay, $routingKey, $isRetryAttempt);

    $this->publishOnExchange(
        $this->getDelayExchange(),
        $body,
        $this->getRoutingKeyForDelay($delay, $routingKey, $isRetryAttempt),  // 🎯 USA ROUTING KEY DIFERENTE
        $headers,
        $amqpStamp
    );
}
```

### 3. Dead Letter Exchange (DLX) Diferente para Retries

La clave está en `createDelayQueue()`:

```php
// vendor/symfony/amqp-messenger/Transport/Connection.php (línea ~220)
private function createDelayQueue(int $delay, ?string $routingKey, bool $isRetryAttempt): \AMQPQueue
{
    $queue = $this->amqpFactory->createQueue($this->channel());
    $queue->setName($this->getRoutingKeyForDelay($delay, $routingKey, $isRetryAttempt));
    $queue->setFlags(\AMQP_DURABLE);
    $queue->setArguments([
        'x-message-ttl' => $delay,
        'x-expires' => $delay + 10000,
        
        // 🎯 LA DIFERENCIA CRÍTICA:
        'x-dead-letter-exchange' => $isRetryAttempt ? '' : $this->exchangeOptions['name'],
        //                          ^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
        // Si es retry: usa default exchange ('') → ROUTING DIRECTO A LA COLA
        // Si no es retry: usa exchange configurado → BROADCAST via fanout
        
        'x-dead-letter-routing-key' => $routingKey ?? '',
    ]);

    return $queue;
}
```

### 4. Nombres de Queue Diferenciados

```php
// vendor/symfony/amqp-messenger/Transport/Connection.php (línea ~245)
private function getRoutingKeyForDelay(int $delay, ?string $finalRoutingKey, bool $isRetryAttempt): string
{
    $action = $isRetryAttempt ? '_retry' : '_delay';  // 🎯 SUFIJO DIFERENTE

    return str_replace(
        ['%delay%', '%exchange_name%', '%routing_key%'],
        [$delay, $this->exchangeOptions['name'], $finalRoutingKey ?? ''],
        $this->connectionOptions['delay']['queue_name_pattern']
    ).$action;
}
```

## Comparación: Symfony 5.4 vs 6.4

### Symfony 5.4 (CON BUG)

```
1. Handler falla
2. SendFailedMessageForRetryListener recibe el mensaje
3. Agrega DelayStamp(1000) y RedeliveryStamp(1)
4. Llama a getSenderForTransport("async")->send($envelope)
5. AmqpSender publica en delay exchange
6. Delay queue usa DLX = "shared_exchange" (fanout)
7. Después del delay, mensaje va a shared_exchange
8. ❌ FANOUT PROPAGA A TODAS LAS COLAS
```

### Symfony 6.4 (SIN BUG)

```
1. Handler falla
2. SendFailedMessageForRetryListener recibe el mensaje
3. Agrega DelayStamp(1000) y RedeliveryStamp(1)
4. Llama a getSenderForTransport("async")->send($envelope)
5. AmqpSender detecta que AmqpReceivedStamp existe
6. Crea AmqpStamp con isRetryAttempt=true y queueName="high"
7. Connection publica en delay exchange
8. Delay queue usa DLX = "" (default exchange) ← 🎯 LA CLAVE
9. Después del delay, mensaje va al default exchange
10. ✅ DEFAULT EXCHANGE ENRUTA DIRECTAMENTE A "high" (routing key)
```

## El Cambio Fundamental

**Symfony 5.4:**
- Delay queue retry → `x-dead-letter-exchange` = "shared_exchange" (fanout)
- Resultado: broadcast a todas las colas conectadas

**Symfony 6.4:**
- Delay queue retry → `x-dead-letter-exchange` = "" (default/direct)
- Resultado: routing directo usando el nombre de cola como routing key

## Evidencia en los Logs

### Symfony 5.4 (Bug presente):
```
Queue created: delay_shared_exchange__4000
DLX: shared_exchange (fanout)
Resultado: mensaje aparece en multiple colas
```

### Symfony 6.4 (Bug resuelto):
```
Queue created: delay_shared_exchange_high_4000_retry
DLX: "" (default exchange)
Routing Key: "high"
Resultado: mensaje solo en cola "high"
```

## Conclusión

**NO** se dejó de usar `ReceivedStamp::getTransportName()`. 

El fix real es:
1. **Marcar explícitamente los retries** con `AmqpStamp::isRetryAttempt()`
2. **Usar el default exchange** (`''`) como DLX para retries
3. **Incluir el nombre de la cola** en el routing key para routing directo
4. **Nombres de queue diferenciados** (`_retry` vs `_delay`)

Esto permite que incluso cuando se reutiliza la configuración del transport original (con fanout exchange), los **retries se enrutan directamente a la cola correcta** sin pasar por el fanout exchange.

## Referencias del Código

- `vendor/symfony/amqp-messenger/Transport/AmqpStamp.php` (líneas 50-60)
- `vendor/symfony/amqp-messenger/Transport/AmqpSender.php` (líneas 20-28)
- `vendor/symfony/amqp-messenger/Transport/Connection.php` (líneas 80-85, 220-240, 245-255)
- `vendor/symfony/messenger/EventListener/SendFailedMessageForRetryListener.php` (línea 80)

## Diagrama del Flujo

```
┌─────────────────────────────────────────────────────────────┐
│ Symfony 6.4: Retry Flow                                     │
└─────────────────────────────────────────────────────────────┘

Message Fails
     │
     ├─→ SendFailedMessageForRetryListener
     │       │
     │       ├─→ getSenderForTransport("async")
     │       │       │
     │       │       └─→ AmqpSender
     │       │               │
     │       │               ├─→ Detecta AmqpReceivedStamp
     │       │               ├─→ Crea AmqpStamp con:
     │       │               │     - isRetryAttempt = true
     │       │               │     - retryRoutingKey = "high"
     │       │               │
     │       │               └─→ Connection::publish()
     │       │                       │
     │       │                       └─→ publishWithDelay()
     │       │                               │
     │       │                               ├─→ Crea delay queue:
     │       │                               │     delay_shared_exchange_high_1000_retry
     │       │                               │
     │       │                               └─→ Queue args:
     │       │                                     - x-dead-letter-exchange: ""
     │       │                                     - x-dead-letter-routing-key: "high"
     │       │
     │       └─→ Mensaje en delay queue (TTL: 1000ms)
     │
     ├─→ [1000ms pasan]
     │
     └─→ Mensaje expira → va al default exchange ("")
             │
             └─→ Default exchange enruta por routing key "high"
                     │
                     └─→ ✅ Solo llega a la cola "high"
```
