# ¿Es posible aplicar el fix de Symfony 6.4 a Symfony 4.4?

## TL;DR

**SÍ, es técnicamente posible**, pero requiere:
1. Extender/sobrescribir 3 clases del Messenger
2. Agregar una propiedad y método a `AmqpStamp`
3. Modificar la lógica de `createDelayQueue()` en `Connection`
4. Sin romper compatibilidad con el resto del código

**¿Vale la pena?** Depende de tu proyecto:
- ✅ **Hazlo si**: No puedes migrar a Symfony 6.4 en el corto plazo y el bug te afecta críticamente
- ❌ **No lo hagas si**: Puedes migrar a Symfony 6+ (solución más limpia y mantenible)

---

## Análisis Detallado

### Diferencias entre Symfony 4.4 y 6.4

#### 1. `AmqpStamp` - Falta el flag `isRetryAttempt`

**Symfony 4.4:**
```php
// vendor/symfony/messenger/Transport/AmqpExt/AmqpStamp.php
final class AmqpStamp implements NonSendableStampInterface
{
    private $routingKey;
    private $flags;
    private $attributes;
    // ❌ NO tiene $isRetryAttempt

    public static function createFromAmqpEnvelope(
        \AMQPEnvelope $amqpEnvelope, 
        self $previousStamp = null  // ❌ NO recibe $retryRoutingKey
    ): self {
        // Siempre usa el routing key del envelope
        return new self(
            $previousStamp->routingKey ?? $amqpEnvelope->getRoutingKey(),
            $previousStamp->flags ?? \AMQP_NOPARAM, 
            $attr
        );
    }
}
```

**Symfony 6.4:**
```php
// vendor/symfony/amqp-messenger/Transport/AmqpStamp.php
final class AmqpStamp implements NonSendableStampInterface
{
    private ?string $routingKey;
    private int $flags;
    private array $attributes;
    private bool $isRetryAttempt = false;  // ✅ TIENE el flag

    public static function createFromAmqpEnvelope(
        \AMQPEnvelope $amqpEnvelope,
        ?self $previousStamp = null,
        ?string $retryRoutingKey = null  // ✅ RECIBE queue name para retry
    ): self {
        // ...
        if (null === $retryRoutingKey) {
            $stamp = new self(...);
        } else {
            $stamp = new self($retryRoutingKey, ...);
            $stamp->isRetryAttempt = true;  // ✅ MARCA como retry
        }
        return $stamp;
    }

    public function isRetryAttempt(): bool  // ✅ GETTER
    {
        return $this->isRetryAttempt;
    }
}
```

#### 2. `AmqpSender` - No pasa el queue name para retries

**Symfony 4.4:**
```php
// vendor/symfony/messenger/Transport/AmqpExt/AmqpSender.php (línea 63)
$amqpReceivedStamp = $envelope->last(AmqpReceivedStamp::class);
if ($amqpReceivedStamp instanceof AmqpReceivedStamp) {
    // ❌ NO pasa el queue name como $retryRoutingKey
    $amqpStamp = AmqpStamp::createFromAmqpEnvelope(
        $amqpReceivedStamp->getAmqpEnvelope(), 
        $amqpStamp
    );
}
```

**Symfony 6.4:**
```php
// vendor/symfony/amqp-messenger/Transport/AmqpSender.php (línea 23)
$amqpReceivedStamp = $envelope->last(AmqpReceivedStamp::class);
if ($amqpReceivedStamp instanceof AmqpReceivedStamp) {
    // ✅ Pasa el queue name Y verifica si es retry
    $amqpStamp = AmqpStamp::createFromAmqpEnvelope(
        $amqpReceivedStamp->getAmqpEnvelope(),
        $amqpStamp,
        $envelope->last(RedeliveryStamp::class) 
            ? $amqpReceivedStamp->getQueueName()  // ✅ Queue name para retry
            : null
    );
}
```

#### 3. `Connection::createDelayQueue()` - DLX siempre usa el exchange configurado

**Symfony 4.4:**
```php
// vendor/symfony/messenger/Transport/AmqpExt/Connection.php (línea ~400)
private function createDelayQueue(int $delay, ?string $routingKey): \AMQPQueue
{
    // ...
    $queue->setArguments([
        'x-message-ttl' => $delay,
        'x-expires' => $delay + 10000,
        // ❌ SIEMPRE usa el exchange configurado (puede ser fanout)
        'x-dead-letter-exchange' => $this->exchangeOptions['name'],
        'x-dead-letter-routing-key' => $routingKey ?? '',
    ]);
    return $queue;
}
```

**Symfony 6.4:**
```php
// vendor/symfony/amqp-messenger/Transport/Connection.php (línea ~220)
private function createDelayQueue(
    int $delay, 
    ?string $routingKey, 
    bool $isRetryAttempt  // ✅ RECIBE flag de retry
): \AMQPQueue {
    // ...
    $queue->setArguments([
        'x-message-ttl' => $delay,
        'x-expires' => $delay + 10000,
        // ✅ CONDICIONAL: default exchange para retries
        'x-dead-letter-exchange' => $isRetryAttempt 
            ? ''  // Default exchange (routing directo)
            : $this->exchangeOptions['name'],  // Exchange configurado
        'x-dead-letter-routing-key' => $routingKey ?? '',
    ]);
    return $queue;
}
```

#### 4. `Connection::publishWithDelay()` - No detecta retries

**Symfony 4.4:**
```php
// vendor/symfony/messenger/Transport/AmqpExt/Connection.php
private function publishWithDelay(
    string $body, 
    array $headers, 
    int $delay, 
    AmqpStamp $amqpStamp = null
) {
    $routingKey = $this->getRoutingKeyForMessage($amqpStamp);
    // ❌ NO detecta si es retry
    
    $this->setupDelay($delay, $routingKey);  // ❌ No pasa flag
    
    $this->publishOnExchange(
        $this->getDelayExchange(),
        $body,
        $this->getRoutingKeyForDelay($delay, $routingKey),  // ❌ No diferencia
        $headers,
        $amqpStamp
    );
}
```

**Symfony 6.4:**
```php
// vendor/symfony/amqp-messenger/Transport/Connection.php
private function publishWithDelay(
    string $body,
    array $headers,
    int $delay,
    ?AmqpStamp $amqpStamp = null
): void {
    $routingKey = $this->getRoutingKeyForMessage($amqpStamp);
    // ✅ DETECTA si es retry
    $isRetryAttempt = $amqpStamp ? $amqpStamp->isRetryAttempt() : false;

    $this->setupDelay($delay, $routingKey, $isRetryAttempt);  // ✅ Pasa flag

    $this->publishOnExchange(
        $this->getDelayExchange(),
        $body,
        // ✅ Nombre diferente para retry (_retry vs _delay)
        $this->getRoutingKeyForDelay($delay, $routingKey, $isRetryAttempt),
        $headers,
        $amqpStamp
    );
}
```

---

## Estrategia de Backport

### Opción 1: Extender las clases (RECOMENDADO)

Crear versiones personalizadas sin modificar vendor:

```php
// src/Messenger/Transport/CustomAmqpStamp.php
namespace App\Messenger\Transport;

use Symfony\Component\Messenger\Transport\AmqpExt\AmqpStamp as BaseAmqpStamp;

class CustomAmqpStamp extends BaseAmqpStamp
{
    private $isRetryAttempt = false;
    private $queueName;

    // Constructor personalizado que acepta $isRetryAttempt
    
    public static function createFromAmqpEnvelopeWithRetry(
        \AMQPEnvelope $amqpEnvelope,
        ?BaseAmqpStamp $previousStamp = null,
        ?string $retryRoutingKey = null
    ): self {
        // Lógica de Symfony 6.4
    }
    
    public function isRetryAttempt(): bool
    {
        return $this->isRetryAttempt;
    }
}
```

```php
// src/Messenger/Transport/CustomAmqpSender.php
namespace App\Messenger\Transport;

use Symfony\Component\Messenger\Transport\AmqpExt\AmqpSender as BaseAmqpSender;

class CustomAmqpSender extends BaseAmqpSender
{
    public function send(Envelope $envelope): Envelope
    {
        // Copiar lógica de Symfony 6.4
        // Usar CustomAmqpStamp::createFromAmqpEnvelopeWithRetry()
    }
}
```

```php
// src/Messenger/Transport/CustomConnection.php
namespace App\Messenger\Transport;

use Symfony\Component\Messenger\Transport\AmqpExt\Connection as BaseConnection;

class CustomConnection extends BaseConnection
{
    // Override createDelayQueue para usar lógica condicional
    private function createDelayQueue(
        int $delay, 
        ?string $routingKey,
        bool $isRetryAttempt = false
    ): \AMQPQueue {
        // ...
        $queue->setArguments([
            'x-message-ttl' => $delay,
            'x-expires' => $delay + 10000,
            'x-dead-letter-exchange' => $isRetryAttempt ? '' : $this->exchangeOptions['name'],
            'x-dead-letter-routing-key' => $routingKey ?? '',
        ]);
        return $queue;
    }
}
```

**Configuración:**
```yaml
# config/services.yaml
services:
    App\Messenger\Transport\CustomConnection:
        # Configurar con parámetros necesarios
    
    App\Messenger\Transport\CustomAmqpSender:
        arguments:
            $connection: '@App\Messenger\Transport\CustomConnection'
```

### Opción 2: Usar Composer Patches (MÁS ARRIESGADO)

Crear un patch que modifique directamente el código de Symfony:

```diff
# patches/symfony-messenger-retry-fix.patch
--- a/vendor/symfony/messenger/Transport/AmqpExt/AmqpStamp.php
+++ b/vendor/symfony/messenger/Transport/AmqpExt/AmqpStamp.php
@@ -20,6 +20,7 @@ final class AmqpStamp implements NonSendableStampInterface
     private $routingKey;
     private $flags;
     private $attributes;
+    private $isRetryAttempt = false;
 
     public function __construct(string $routingKey = null, int $flags = \AMQP_NOPARAM, array $attributes = [])
     {
@@ -43,11 +44,20 @@ final class AmqpStamp implements NonSendableStampInterface
         return $this->attributes;
     }
 
-    public static function createFromAmqpEnvelope(\AMQPEnvelope $amqpEnvelope, self $previousStamp = null): self
+    public static function createFromAmqpEnvelope(\AMQPEnvelope $amqpEnvelope, self $previousStamp = null, string $retryRoutingKey = null): self
     {
         // ... código de atributos ...
         
-        return new self($previousStamp->routingKey ?? $amqpEnvelope->getRoutingKey(), $previousStamp->flags ?? \AMQP_NOPARAM, $attr);
+        if (null === $retryRoutingKey) {
+            return new self($previousStamp->routingKey ?? $amqpEnvelope->getRoutingKey(), $previousStamp->flags ?? \AMQP_NOPARAM, $attr);
+        }
+        
+        $stamp = new self($retryRoutingKey, $previousStamp->flags ?? \AMQP_NOPARAM, $attr);
+        $stamp->isRetryAttempt = true;
+        return $stamp;
+    }
+    
+    public function isRetryAttempt(): bool {
+        return $this->isRetryAttempt;
     }
 
     // ... resto del código ...
```

**Pros:**
- Funciona exactamente como Symfony 6.4
- No necesitas cambiar configuración de servicios

**Contras:**
- ⚠️ Se sobrescribe en cada `composer install/update`
- ⚠️ Puede romperse con actualizaciones de Symfony
- ⚠️ Difícil de mantener

---

## Prueba de Concepto

### Paso 1: Crear las clases personalizadas

Necesitarías crear al menos 3 clases:
1. `CustomAmqpStamp` con `isRetryAttempt`
2. `CustomAmqpSender` que use el stamp personalizado
3. `CustomConnection` con lógica condicional en `createDelayQueue`

### Paso 2: Registrar servicios

```yaml
# config/services.yaml
services:
    App\Messenger\Transport\CustomAmqpStamp:
        # No se registra directamente, se crea en el sender
        
    App\Messenger\Transport\CustomConnection:
        arguments:
            $connectionOptions: '%env(MESSENGER_TRANSPORT_DSN)%'
            # ... otros argumentos necesarios
    
    App\Messenger\Transport\CustomAmqpSender:
        arguments:
            $connection: '@App\Messenger\Transport\CustomConnection'
            $serializer: '@messenger.transport.native_php_serializer'
```

### Paso 3: Configurar transport custom

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        transports:
            async:
                dsn: '%env(MESSENGER_TRANSPORT_DSN)%'
                serializer: messenger.transport.native_php_serializer
                # Usar factory personalizado
                options:
                    transport_factory: 'App\Messenger\Transport\CustomAmqpTransportFactory'
```

---

## Riesgos y Consideraciones

### ✅ Ventajas
1. **Fix probado**: Usa la misma lógica que Symfony 6.4
2. **No invasivo**: No modifica vendor directamente (Opción 1)
3. **Reversible**: Fácil de deshacer si migras a Symfony 6

### ⚠️ Riesgos
1. **Complejidad**: Requiere entender bien el funcionamiento interno
2. **Mantenimiento**: Tienes que mantener código personalizado
3. **Testing**: Necesitas probar exhaustivamente
4. **Compatibilidad**: Puede haber edge cases no considerados

### ❌ Limitaciones
1. **No es un fix oficial**: No tiene el respaldo de Symfony
2. **Documentación**: Tendrás que documentar para tu equipo
3. **Actualizaciones**: Puede complicar updates de Symfony

---

## Recomendación Final

### Si tu proyecto puede migrar a Symfony 6.4:
```
✅ MIGRA A SYMFONY 6.4
   - Fix oficial y probado
   - Mejor performance general
   - Soporte LTS hasta 2027
   - Menos deuda técnica
```

### Si NO puedes migrar (por ahora):
```
1. Evalúa el impacto real del bug en producción
2. Si es crítico: Implementa Opción 1 (Clases personalizadas)
3. Si no es crítico: Usa workaround temporal (exchanges separados)
4. Planifica migración a Symfony 6.4 en próximos 6-12 meses
```

### Workaround Temporal (sin código personalizado):

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        transports:
            async:
                dsn: 'amqp://guest:guest@rabbitmq:5672/%2f/high?exchange[name]=high_exchange&exchange[type]=direct'
                # ✅ Cada transport su propio exchange directo
                retry_strategy:
                    max_retries: 3
            
            another_queue:
                dsn: 'amqp://guest:guest@rabbitmq:5672/%2f/other?exchange[name]=other_exchange&exchange[type]=direct'
                # ✅ Exchange separado, sin fanout
```

**Pros del workaround:**
- ✅ Sin código personalizado
- ✅ Sin patches
- ✅ Fácil de implementar

**Contras del workaround:**
- ❌ No puedes usar fanout exchanges
- ❌ Menos flexible
- ❌ No resuelve el problema arquitectural

---

## Conclusión

**Es POSIBLE pero NO RECOMENDADO** hacer el backport completo del fix a Symfony 4.4.

**Mejor estrategia:**
1. **Corto plazo**: Usa exchanges directos (workaround)
2. **Mediano plazo**: Planifica migración a Symfony 6.4
3. **Último recurso**: Implementa clases personalizadas (solo si es crítico y no puedes migrar)

La inversión de tiempo en backport es comparable a la migración a Symfony 6.4, pero esta última te da muchos más beneficios a largo plazo.
