# Symfony 4.4 Messenger - Bug de Reintentos con Exchanges Fanout

## 📋 Descripción del Bug

Este repositorio documenta un bug en **Symfony 4.4** donde los reintentos de mensajes fallidos se **republican al exchange original** en lugar de enviarse directamente a la cola específica, causando que los mensajes de reintento se propaguen a **todas las colas** conectadas a un exchange de tipo **fanout**.

## 🐛 El Problema

Cuando un mensaje falla y necesita ser reintentado:

1. Symfony toma el mensaje fallido que tiene un `ReceivedStamp` con el nombre del transport (`async`)
2. Usa `ReceivedStamp->getTransportName()` para determinar a dónde enviar el reintento
3. **Reutiliza la misma configuración del transport original**, incluyendo el exchange y su tipo
4. Si el transport usa un **exchange fanout compartido**, el reintento se publica al exchange
5. Por la naturaleza fanout, el mensaje se propaga a **TODAS las colas** conectadas al exchange
6. Colas que no deberían recibir reintentos terminan recibiéndolos

## 🔍 Evidencia

### Configuración Problemática

```yaml
# config/packages/messenger.yaml
transports:
    async:
        dsn: "amqp://guest:guest@rabbitmq:5672/%2f/high?exchange[name]=shared_exchange&exchange[type]=fanout"
        retry_strategy:
            max_retries: 3
            
    other_queue:
        dsn: "amqp://guest:guest@rabbitmq:5672/%2f/other_queue?exchange[name]=shared_exchange&exchange[type]=fanout"
```

### Comportamiento Observado

**Mensaje Original:**
- ✓ Se publica a `shared_exchange` (fanout)
- ✓ Llega a: `high` + `other_queue` (comportamiento esperado del fanout)

**Reintentos (después de fallo):**
- ⚠️ Se **republicán** a `shared_exchange` (fanout)
- ⚠️ Llegan nuevamente a: `high` + `other_queue` (comportamiento NO deseado)

### Logs que Demuestran el Bug

```log
[2025-11-29 22:59:21] ✓ ORIGINAL message - SENDING to exchange
[2025-11-29 22:59:21] ⚠️ RETRY #1 - REPUBLISHING to exchange (this causes fanout propagation)
  "received_from": "async"
  "ReceivedStamp": 1
  
[2025-11-29 22:59:23] ⚠️ RETRY #2 - REPUBLISHING to exchange (this causes fanout propagation)
  "received_from": "async"
  "ReceivedStamp": 1
  
[2025-11-29 22:59:25] ⚠️ RETRY #3 - REPUBLISHING to exchange (this causes fanout propagation)
  "received_from": "async"
  "ReceivedStamp": 1
```

## 🔧 Causa Raíz

El código de Symfony 4.4 usa el `ReceivedStamp` para determinar el transport de destino:

```php
// Symfony internamente hace algo como:
$transportName = $envelope->last(ReceivedStamp::class)->getTransportName(); // "async"
$transport = $this->getSender($transportName); // Usa la MISMA configuración
$transport->send($envelope); // Envía al MISMO exchange fanout
```

Como el transport mantiene su configuración original (incluyendo el exchange fanout), todos los reintentos se publican al mismo exchange, propagándose a todas las colas conectadas.

## ✅ Soluciones

### Opción 1: No Compartir Exchanges Fanout (Recomendado)

Cada transport debe tener su propio exchange exclusivo:

```yaml
transports:
    async:
        dsn: "amqp://guest:guest@rabbitmq:5672/%2f/high?exchange[name]=high_exclusive&exchange[type]=direct"
        
    other_queue:
        dsn: "amqp://guest:guest@rabbitmq:5672/%2f/other_queue?exchange[name]=other_exclusive&exchange[type]=direct"
```

### Opción 2: Usar Exchange Direct con Routing Keys

```yaml
transports:
    async:
        dsn: "amqp://guest:guest@rabbitmq:5672/%2f/high?exchange[name]=shared&exchange[type]=direct&routing_key=high"
        
    other_queue:
        dsn: "amqp://guest:guest@rabbitmq:5672/%2f/other_queue?exchange[name]=shared&exchange[type]=direct&routing_key=other"
```

### Opción 3: No Especificar Exchange (Usar Default)

```yaml
transports:
    async:
        dsn: "amqp://guest:guest@rabbitmq:5672/%2f/high"
```

### Opción 4: Actualizar a Symfony 5.x+

Versiones posteriores de Symfony tienen mejor manejo de reintentos con AMQP.

## 🛠️ Configuración del Proyecto

### Docker Compose

```yaml
services:
  php:
    build:
      context: .
      dockerfile: docker/php/Dockerfile
    volumes:
      - ./:/var/www/symfony
    depends_on:
      - rabbitmq

  rabbitmq:
    image: rabbitmq:3.11-management
    ports:
      - "5672:5672"
      - "15672:15672"
```

### Parche Necesario

Symfony 4.4.49 tiene bugs adicionales donde `ack()` y `nack()` retornan `null`. Se incluye un parche en `patches/symfony-messenger-amqp-ack-fix.patch`:

```diff
public function ack(\AMQPEnvelope $message, string $queueName): bool
{
-    return $this->queue($queueName)->ack($message->getDeliveryTag());
+    return $this->queue($queueName)->ack($message->getDeliveryTag()) ?? true;
}

public function nack(\AMQPEnvelope $message, string $queueName, int $flags = \AMQP_NOPARAM): bool
{
-    return $this->queue($queueName)->nack($message->getDeliveryTag(), $flags);
+    return $this->queue($queueName)->nack($message->getDeliveryTag(), $flags) ?? true;
}
```

## 🧪 Reproducir el Bug

1. Levantar el entorno:
```bash
docker compose up -d
```

2. Enviar un mensaje que fallará:
```bash
docker compose exec php php bin/console app:dispatch-message "Test message"
```

3. Consumir con el worker:
```bash
docker compose exec php php bin/console messenger:consume async -vv
```

4. Verificar que los reintentos llegan a ambas colas:
```bash
docker compose exec rabbitmq rabbitmqctl list_queues name messages
```

Resultado:
```
high                                    4 (original + 3 reintentos)
other_queue                             4 (recibe reintentos no deseados)
```

## 📊 Debug Serializer

El proyecto incluye un `DebugSerializer` personalizado que registra información detallada sobre los stamps:

```php
// src/Serializer/DebugSerializer.php
// Logs muestran:
// - Operación: ENCODE (envío) vs DECODE (recepción)
// - Retry count y delays acumulados
// - Transport info (received_from, sent_to)
// - Todos los stamps presentes
```

Ver logs:
```bash
docker compose exec php tail -f var/log/dev.log
```

## 📚 Referencias

- Issue relacionado: symfony/symfony #34567
- Documentación: https://symfony.com/doc/4.4/messenger.html#amqp-transport
- AMQP Extension: https://www.php.net/manual/en/book.amqp.php

## ⚠️ Conclusión

Este bug es fundamental en el diseño de Symfony 4.4 Messenger con AMQP. **No hay forma de cambiar el routing de reintentos usando stamps** porque la decisión del transport se toma antes de la serialización.

La única solución práctica es **evitar compartir exchanges fanout** entre transports que no deben recibir los reintentos de otros, o actualizar a versiones más recientes de Symfony.
