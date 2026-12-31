# rasuvaeff/outbox

[![Stable Version](https://poser.pugx.org/rasuvaeff/outbox/v/stable)](https://packagist.org/packages/rasuvaeff/outbox)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/outbox/downloads)](https://packagist.org/packages/rasuvaeff/outbox)
[![Build](https://github.com/rasuvaeff/outbox/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/outbox/actions)
[![Static analysis](https://github.com/rasuvaeff/outbox/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/outbox/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/outbox/level.svg)](https://shepherd.dev/github/rasuvaeff/outbox)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/outbox/php)](https://packagist.org/packages/rasuvaeff/outbox)
[![License](https://poser.pugx.org/rasuvaeff/outbox/license)](https://packagist.org/packages/rasuvaeff/outbox)
[English version](README.md)

Реализация паттерна transactional outbox без привязки к фреймворку. Предоставляет stateless-ядро
для надёжной публикации сообщений с настраиваемыми политиками повторов.

> Используете AI-ассистента? В [llms.txt](llms.txt) — компактный API-справочник.
> Проекты с Composer-плагином [llm/skills](https://github.com/roxblnfk/skills) дополнительно получают agent-скилл этого пакета в `.agents/skills/` автоматически при установке.

## Требования

- PHP 8.3 – 8.6
- `psr/clock` ^1.0
- `psr/log` ^3.0

## Установка

```bash
composer require rasuvaeff/outbox
```

## Использование

### Запись сообщения

```php
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\Outbox;

$clock = new class implements ClockInterface {
    public function now(): DateTimeImmutable { return new DateTimeImmutable(); }
};

$storage = new InMemoryStorage(); // для реальной базы — rasuvaeff/outbox-pdo или rasuvaeff/yii3-outbox-db
$outbox = new Outbox(storage: $storage, clock: $clock);

$message = $outbox->record(
    type: 'order.created',
    payload: json_encode(['orderId' => 42]),
    aggregateId: 'order-42',
);
```

### Транзакционная гарантия

Паттерн оправдывает своё название только тогда, когда запись в outbox
коммитится **атомарно с той бизнес-записью, которую она описывает**. Ядро не
может это обеспечить: оно не открывает транзакцию и ничего не знает о вашем
соединении. Отсюда две обязанности на стороне приложения:

1. Вызывать `record()` внутри той же транзакции БД, что и бизнес-запись.
2. Использовать хранилище, пишущее через то же соединение, что и бизнес-таблицы
   — `rasuvaeff/outbox-pdo` принимает `\PDO` приложения, а
   `rasuvaeff/yii3-outbox-db` — `ConnectionInterface` именно ради этого.

```php
$db->transaction(static function () use ($orders, $outbox, $order, $json): void {
    $orders->insert($order);

    $outbox->record(
        type: 'order.created',
        payload: $json,
        aggregateId: $order->id,
    );
});
```

Нарушьте любую из двух — и гарантии нет: закоммитили заказ без сообщения, и
событие потеряно навсегда; закоммитили сообщение без заказа, и потребители
увидят событие, которого не было. Хранилище поверх другой БД (или поверх
брокера сообщений) такую гарантию не даёт в принципе, а `InMemoryStorage` —
тестовый дубль, а не долговечное хранилище.

### Идентификаторы сообщений

Id сообщения — это первичный ключ таблицы outbox и то, по чему потребитель
отсекает повторы. Управлять им можно двумя способами.

**Передать id доменного события** — правильный выбор всегда, когда сообщение
отражает событие, у которого идентификатор уже есть. Повторная публикация того
же события тогда не порождает второй id, и потребителю есть по чему
дедуплицировать:

```php
$outbox->record(
    type: 'order.created',
    payload: $json,
    aggregateId: 'order-42',
    id: $domainEvent->getId(),
);
```

**Забиндить генератор** — для сообщений, у которых доменного id нет.
`RandomHexIdGenerator` по умолчанию даёт 32 случайных hex-символа; упорядоченный по времени id заставляет вставки идти в
конец, а не разбрасываться по страницам InnoDB, и даёт стабильный порядок
выборки пачек:

```php
use Rasuvaeff\Outbox\MessageIdGeneratorInterface;

// symfony/uid
final readonly class Uuid7IdGenerator implements MessageIdGeneratorInterface
{
    public function generate(): string
    {
        return \Symfony\Component\Uid\Uuid::v7()->toRfc4122();
    }
}

// ramsey/uuid — так же монотонен внутри одной миллисекунды
final readonly class RamseyUuid7IdGenerator implements MessageIdGeneratorInterface
{
    public function generate(): string
    {
        return \Ramsey\Uuid\Uuid::uuid7()->toString();
    }
}

$outbox = new Outbox(storage: $storage, clock: $clock, idGenerator: new Uuid7IdGenerator());
```

Пакет не поставляет реализацию UUID и не зависит ни от одной UUID-библиотеки:
готовые хранилища вмещают id до 255 байт, поэтому подходит любой формат, а
выбор остаётся за вами.

### Запись нескольких сообщений сразу

Запрос, породивший пять событий, записывает пять сообщений. `recordMany()`
принимает черновики — всё, что принимает `record()`, минус то, что outbox
заполняет сам, — читает часы один раз, чтобы батч был одним моментом в
истории outbox, и пишет их через `saveBatch()` — одним запросом там, где
бэкенд это умеет. Только новые сообщения: id, который уже есть в хранилище, —
ошибка бэкенда. Транзакционное обязательство то же, что у `record()`:

```php
use Rasuvaeff\Outbox\OutboxMessageDraft;

$messages = $outbox->recordMany([
    new OutboxMessageDraft(type: 'order.created', payload: $created, aggregateId: 'order-42'),
    new OutboxMessageDraft(type: 'order.paid', payload: $paid, aggregateId: 'order-42', id: $paidEvent->getId()),
]);
// list<OutboxMessage> в заданном порядке; пустой список ничего не трогает
```

### Приоритет сообщений

В одном outbox обычно лежат и массовый поток (HTTP-журнал, тысячи строк в
минуту), и редкие сообщения, которых кто-то ждёт (запись аудита, которую
администратор рассчитывает увидеть через секунды). Когда приёмник недоступен
и копится очередь, claim строго по времени сначала выгребает весь массовый
бэклог и только потом эти несколько сообщений. `priority` меняет порядок:

```php
$outbox->record(type: 'audit.entry', payload: $json, priority: 10);
$outbox->record(type: 'http.exchange', payload: $json);               // priority 0
```

Хранилище отдаёт сообщения по `priority` по убыванию, затем по `createdAt` по
возрастанию — все подходящие сообщения старшего приоритета раньше любого
младшего; равные приоритеты сохраняют прежний порядок по времени, так что
outbox без приоритетов работает ровно как раньше. Политика повторов
действует по-прежнему: сообщение с высоким приоритетом в окне backoff не
берётся.

Порядок строгий — старения нет. Тип, порождающий сообщения быстрее, чем
потребитель их разбирает, заморил бы всё, что ниже, поэтому приоритет выше 0
давать только малообъёмным типам, которые сами никогда не заполняют claim.
Диапазон — `OutboxMessage::MIN_PRIORITY`..`MAX_PRIORITY` (-32768..32767,
`SMALLINT` в любой SQL-БД); вне его draft и сообщение бросают
`InvalidArgumentException`. `Serializer` переносит поле; JSON без него
десериализуется с приоритетом 0.
`InMemoryStorage`, `rasuvaeff/outbox-pdo` и `rasuvaeff/yii3-outbox-db` хранят
приоритет и сортируют по нему захват.

### Реализация хранилища

Хранилище обслуживает двух вызывающих, и их записи нельзя смешивать:

- `save()` и `saveBatch()` **записывают** сообщение. Они принадлежат
  приложению, вызываются через `Outbox` и владеют строкой: `save()` вставляет
  её или заменяет по id.
- `release()`, `markFailed()`, `markPublished()` и `markPublishedBatch()`
  записывают, что **воркер** сделал с захваченным сообщением. Они только
  обновляют существующую строку.

Воркер, умеющий вставлять, вернул бы строку, которую приложение удалило, пока
шла доставка: при очистке или при стирании данных субъекта. Поэтому это
отдельные методы, а не один upsert.

`claimReady()` — примитив, на котором держится весь цикл опроса: `Processor`
вызывает его, а не `findPending()`. Он обязан атомарно перевести сообщения в
`Processing` и вернуть их, чтобы два воркера на одной таблице никогда не
получили одно сообщение, и ставит на каждую выданную копию **токен захвата**.
`findPending()` — его аналог только для чтения: годится для дашбордов и
диагностики, но не для выборки воркером.

```php
use Rasuvaeff\Outbox\StorageInterface;
use Rasuvaeff\Outbox\OutboxMessage;

final class DbStorage implements StorageInterface
{
    public function save(OutboxMessage $message): void
    {
        // INSERT INTO outbox ... ON CONFLICT(id) DO UPDATE ..., claimed_by = NULL
        // Must run on the caller's connection so it commits with the business write.
    }

    public function saveBatch(array $messages): void
    {
        // INSERT INTO outbox (...) VALUES (...), (...), (...)  -- new rows only;
        // a unique violation becomes DuplicateMessageException
    }

    public function claimReady(
        DateTimeImmutable $now,
        array $readyThresholds,
        int $maxAttempts,
        array $types = [],
        int $limit = 1000,
    ): array {
        // Atomically: SELECT ids WHERE status = 'pending' [AND type IN (:types)]
        //     AND (attempts >= :maxAttempts
        //          OR last_attempt_at IS NULL
        //          OR last_attempt_at <= :thresholdForItsAttemptCount)
        //   ORDER BY priority DESC, created_at LIMIT :limit
        // then UPDATE outbox SET status = 'processing', claimed_by = :token, claimed_at = :now
        //   WHERE id IN (...) AND status = 'pending'
        // and return the rows read back by :token, each ->withClaimToken($token).
    }

    public function release(OutboxMessage $message): bool
    {
        // UPDATE outbox SET status = 'pending', attempts = ?, last_attempt_at = ?, claimed_by = NULL
        //   WHERE id = ? AND status = 'processing' AND claimed_by = :token
        // return whether a row was updated
    }

    public function markPublished(OutboxMessage $message): void
    {
        // UPDATE outbox SET status = 'published', ... WHERE id = ?   -- no token, no status
    }

    public function markPublishedBatch(array $messages): void
    {
        // UPDATE outbox SET status = 'published', ... WHERE id IN (:ids)
    }

    public function markFailed(OutboxMessage $message): bool
    {
        // UPDATE outbox SET status = 'failed', ... WHERE id = ?
        //   AND status = 'processing' AND claimed_by = :token      -- a claimed copy
        //   AND status IN ('pending', 'processing')                -- a copy without a token
    }

    public function findPending(array $types = [], int $limit = 1000): array
    {
        // SELECT * FROM outbox WHERE status = 'pending' [AND type IN (:types)] LIMIT :limit
        // Read-only: two workers would both get the same rows.
    }

    public function getById(string $id): ?OutboxMessage
    {
        // SELECT * FROM outbox WHERE id = ?
    }
}
```

Условие `attempts >= :maxAttempts` — не оптимизация, убирать его нельзя.
Сообщение без попыток нельзя повторить, остаётся только пометить его `Failed`,
а `Processor` может это сделать лишь с сообщением, которое ему выдало
хранилище. Отфильтруйте его, и его уже ничто не завершит: оно останется
`Pending` навсегда, невидимое для алерта на `Failed`.

`$readyThresholds` приходит из `RetryPolicy::readyThresholds($now)`: для числа
попыток это самый поздний `lastAttemptAt`, при котором сообщение готово в момент
`$now`. Задержка — дело ядра, реализация не должна вычислять её сама. Сообщение
берёт порог старшего ключа, не превышающего его число попыток; ниже младшего
ключа — порог младшего; при пустой карте ничего не придерживается.
`RetryPolicy` ждёт одну и ту же задержку после каждой попытки и отдаёт карту из
одной записи, но хранилище обязано читать её как карту: это позволит позже
добавить растущую задержку без нового контракта хранилища. В SQL это одно
сравнение на ключ:

```sql
OR (attempts <= 1 AND last_attempt_at <= :t1)
OR (attempts  = 2 AND last_attempt_at <= :t2)
OR (attempts >= 3 AND last_attempt_at <= :t3)
```

`$now` — момент захвата по часам вызывающего. Хранилище, которое записывает
время захвата для `findStaleClaims()`, записывает `$now`: тогда пороги и возраст
захвата измеряются одними часами, а не часами воркера и базы.

`saveBatch()` записывает только новые сообщения. Id, который в хранилище уже
есть или встречается в списке дважды, — это `DuplicateMessageException`, и из
списка не записывается ничего. Так на каждом бэкенде, поэтому вызывающий
`Outbox::recordMany()` отличит повторный id от отказа базы.
`ProcessingResult::$skipped` считает сообщения, которые батч захватил и нашёл
неготовыми; хранилище, применяющее порог, таких не выдаёт, и счётчик равен `0`.

Оставить подтверждённую строку как `Published` или удалить её — решает
хранилище, а не вызывающий, и это решение общее для `markPublished()` и
`markPublishedBatch()`. `Processor` публикует по одному сообщению и вызывает
`markPublished()`: пакетное подтверждение расширило бы окно, в котором сбой
приводит к повторной доставке уже отправленных сообщений. Потребитель, который
доставляет батч целиком — одной вставкой в аналитическое хранилище, —
подтверждает его через `markPublishedBatch()`.

### Токены захвата и потерянные захваты

Воркер может потерять захват, пока ещё доставляет: он оказался медленнее порога
устаревших захватов, захват сняли и сообщение взял другой воркер; либо
приложение удалило или перезаписало строку. Всё, что воркер запишет после
этого, относится к сообщению, которое ему уже не принадлежит.

| Воркер вызывает | Результат |
|---|---|
| `release()` | Отказ, `false`: строка не в `Processing` под этим токеном. Ничего не пишется: опубликованное сообщение не возвращается в `Pending`, удалённое не появляется снова |
| `markFailed()` | Отказ, `false`: сообщение, доставленное другим воркером, не должно стать `Failed` |
| `markPublished()` | Проходит. Доставка состоялась, и подтверждение верно, кто бы ни держал строку; отказ лишь гарантировал бы вторую доставку. Удалённая строка остаётся удалённой |

`Processor` пишет отказ в лог как предупреждение
(`Outbox message claim was lost before its outcome was recorded`, с полями
`messageId`, `attempts` и `write`) и идёт дальше: сообщение теперь чужое.
Попытка, потраченная медленным воркером, не записывается.

Копия без токена — прочитанная через `getById()` или `findPending()` — не
проверяется по токену: `release()` достаточно строки в `Processing`,
`markFailed()` — строки в `Pending` или `Processing`.

Для приложения из этого следует:

- **Новые данные записывайте под новым id.** `save()` заменяет по id, поэтому
  повторная запись `mail:7`, пока доставляется прежний payload, позволит
  подтверждению той доставки закрыть и новое сообщение.
- **Доставка остаётся «хотя бы один раз».** Перехваченное сообщение доставят оба
  воркера; потребитель отсеивает повтор по id.

### Эксплуатация outbox

`ManageableStorageInterface` расширяет `StorageInterface` тем, что нужно
дашборду, служебной задаче и консольной команде, но не воркеру. Его реализуют
`InMemoryStorage`, `rasuvaeff/outbox-pdo` и `rasuvaeff/yii3-outbox-db`.

```php
use Rasuvaeff\Outbox\ManageableStorageInterface;

if ($storage instanceof ManageableStorageInterface) {
    $stats = $storage->stats();
    $stats->pending;                          // int
    $stats->processing;                       // int
    $stats->failed;                           // int
    $stats->published;                        // int
    $stats->total();                          // sum
    $stats->countOf(OutboxStatus::Failed);    // by enum case
    $stats->oldestPendingCreatedAt;           // ?DateTimeImmutable
    $stats->oldestPendingAgeSeconds($now);    // ?int — the gauge to alert on

    $storage->releaseStaleClaims($now->modify('-15 minutes')); // int: claims put back
    $storage->deleteByStatus(OutboxStatus::Published, $now->modify('-7 days'));
    $storage->deleteByAggregate(['user-42']); // erase what the outbox holds about a subject
}

$moved = $outbox->requeueFailed(types: ['order.created'], limit: 500);
// every Failed message of that type is Pending again with attempts reset;
// a storage that is not manageable makes this throw LogicException
```

- **Очередь.** `Processing`, который только растёт, значит, что воркеры
  умирают посреди батча; растущий `Failed` — что сломан паблишер. Снимок — это
  датчик, а не журнал: два вызова вокруг параллельной записи могут разойтись.
- **Устаревшие захваты.** Воркер, убитый между захватом и записью исхода,
  оставляет сообщения в `Processing`. `findStaleClaims()` перечисляет захваты
  старше порога, `releaseStaleClaims()` возвращает их в `Pending`, не тратя
  попытку. Запускайте по расписанию с порогом заметно выше самой долгой
  доставки: слишком рано снятый захват означает вторую доставку.
- **Сообщение, которое убивает воркер.** Снятие захвата не тратит попытку,
  поэтому политика повторов не остановит сообщение, на котором воркер каждый раз
  падает. Оно возвращается бесконечно вместе с сообщениями из той же пачки, а
  его id снова и снова появляется в `findStaleClaims()`. Переведите его в
  `Failed` вручную: прочитайте через `getById($id)` и передайте копию в
  `markFailed()`, затем верните остальные. Чем меньше пачка, тем меньше соседей
  задерживается.
- **Повторная постановка.** Сообщение попадает в `Failed`, когда кончились
  попытки или паблишер объявил ошибку окончательной. `requeue()` двигает только
  то сообщение, которое хранилище *сейчас* держит как `Failed`; то, до которого
  раньше добрался воркер или другой оператор, не трогается и не считается.
- **Очистка.** `deleteByStatus()` удаляет всё в заданном статусе, при желании
  только созданное раньше момента. `deleteByAggregate()` удаляет все сообщения
  указанных агрегатов в любом статусе (пустой список ничего не удаляет);
  вызывайте его в транзакции, стирающей самого субъекта. Сообщение, которое в
  этот момент доставляется, ещё может дойти до потребителя, но вернуться в
  хранилище не может.

### Реализация паблишера

```php
use Rasuvaeff\Outbox\PublisherInterface;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\PublishException;

final class RabbitPublisher implements PublisherInterface
{
    public function publish(OutboxMessage $message): void
    {
        try {
            // publish to RabbitMQ, Kafka, etc.
        } catch (\Throwable $e) {
            throw new PublishException(
                message: $e->getMessage(),
                outboxMessage: $message,
                previous: $e,
            );
        }
    }
}
```

Любой `PublishException` повторяется, пока `RetryPolicy` не исчерпает
попытки. Когда паблишер знает, что повтор ничего не исправит — получатель
исчез (410), payload отвергнут как невалидный, — он говорит об этом, и
`Processor` сразу помечает сообщение `Failed`, вместо того чтобы тратить
оставшиеся попытки на откладывание алерта:

```php
throw PublishException::terminal(
    message: sprintf('Endpoint %s returned 410 Gone', $endpoint),
    outboxMessage: $message,
);
```

### Обработка outbox

```php
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\RetryPolicy;

$processor = new Processor(
    storage: $storage,
    publisher: $publisher,
    retryPolicy: new RetryPolicy(maxAttempts: 3, delaySeconds: 60),
    clock: $clock,
    batchSize: 100,
);

$result = $processor->process();
// $result->published — successfully published
// $result->failed   — сбои публикации и сообщения с исчерпанными попытками
// $result->skipped  — захвачены, но не готовы к повтору; 0 с хранилищем,
//                     которое применяет задержку в самом захвате, как и должно
```

### Общее хранилище для нескольких потребителей

`Processor` забирает **все** ожидающие сообщения хранилища независимо от
типа. На хранилище, которое делит с другим потребителем, забирающим по типу —
`ClickHouseOutboxExporter` из `rasuvaeff/yii3-outbox-clickhouse`, второй
`Processor` с другим паблишером, — это потеря данных: нескоупленный процессор
забирает чужие сообщения, его паблишер делает с незнакомым типом что умеет
(вебхук-паблишер без эндпоинтов молча подтверждает), и сообщение оказывается
`Published` раньше, чем его увидит потребитель, для которого оно предназначено.

Ограничивайте каждый процессор своими типами:

```php
$webhooks = new Processor(
    storage: $storage,
    publisher: $webhookPublisher,
    retryPolicy: $policy,
    clock: $clock,
    types: ['order.created', 'order.paid'],
);

$broker = new Processor(
    storage: $storage,
    publisher: $rabbitPublisher,
    retryPolicy: $policy,
    clock: $clock,
    types: ['inventory.reserved'],
);
```

Скоуп пробрасывается в `claimReady()`, так что ограниченный
процессор чужое сообщение даже не видит. Без скоупа (`types: null`, по умолчанию)
процессор забирает всё — это верно для обычного случая «одно хранилище, один
потребитель».

Пустой список — это скоуп, в котором ничего нет: `types: []` не забирает
ничего. Это важно, когда список вычисляется, например как типы, у которых
сейчас есть подписчик: если он оказался пустым, процессор не должен начать
забирать все типы — именно те сообщения, которые ему не нужны.

### Поведение повторов

При сбое публикации:
- Если attempts < `maxAttempts` → сообщение остаётся `Pending`, будет повторено через `delaySeconds`
- Если attempts >= `maxAttempts` → сообщение помечается `Failed` (терминальный статус)
- Если паблишер бросил `PublishException::terminal()` → сообщение сразу
  помечается `Failed` независимо от числа попыток; в warning-лог попадает
  `terminal: true`

Каждое заклеймленное батчем сообщение покидает `Processing`. Сообщение, которое
пришло в claim с уже исчерпанными попытками — восстановленное из бэкапа или
оставшееся после `markFailed()`, не доехавшего до базы, — сразу помечается
`Failed`, а не возвращается в `Pending`: иначе оно вечно ходило бы по
кругу claim → skip → release, и алерт по `Failed` никогда бы не сработал.

Паблишер, бросивший что-то кроме `PublishException`, — это баг, и `process()`
пробрасывает исключение дальше, а не молча ретраит его как проблему доставки.
Перед этим текущее сообщение сохраняется по политике повторов, а все сообщения,
которые батч успел заклеймить, но не успел обработать, освобождаются обратно в
`Pending` (или помечаются `Failed`, если попытки исчерпаны и у них), — в
`Processing` не остаётся ничего, что потом придётся доставать руками через SQL.

То же самое, когда падает не паблишер, а storage. Если `markPublished()` бросил
после успешного `publish()`, сообщение до потребителя дошло, а запись об этом —
нет. Подтверждение получает вторую попытку; если не удалась и она, сообщение
возвращается в `Pending`, и следующий прогон опубликует его снова.
**Пакет доставляет минимум один раз**, а ключ дедупликации на стороне
потребителя — id сообщения; оставить строку в `Processing` означало бы оставить
строку, которую этот API сдвинуть не может. Эта ветка логирует
`Outbox message was published but could not be marked published`, а не
предупреждение про паблишер: во время инцидента со storage дежурного не нужно
отправлять дебажить паблишер.

Так же и с любой другой записью итога — `release()` после ретраибельного сбоя,
`markFailed()` после терминального или для исчерпанного сообщения: если она
бросила, сообщение всё равно записывается с тем итогом, который должно было
получить, а потраченная попытка учитывается.

Запись, которая не упала, а получила *отказ*, — другой случай: воркер потерял
захват, и сообщение остаётся тому, кто держит его сейчас, — см.
[Токены захвата и потерянные захваты](#токены-захвата-и-потерянные-захваты).

Освобождение батча по своей природе best-effort: оно обращается к тому же
storage, который, вполне возможно, и уронил батч. Каждая его запись — итог
текущего сообщения и каждое возвращаемое сообщение — получает вторую попытку,
так что единичный сбой вызова (deadlock, ошибка сериализации, оборванное
соединение) не оставляет строку в `Processing`; лежащему storage ничего не
сообщить. Что оно гарантирует — так это что его собственные сбои логируются
(`Failed to persist an outbox message while aborting the batch`,
`Failed to release a claimed outbox message`), а не бросаются: пойманное
исключение всегда то, которое уронило батч, а не симптом, возникший при реакции
на него. Логгер, который бросает исключения, тоже ничего не меняет: они
отбрасываются.

```php
$policy = new RetryPolicy(maxAttempts: 3, delaySeconds: 60);

$policy->shouldRetry($message);           // bool — attempts remaining?
$policy->isReadyForRetry($message, $now); // bool — delay elapsed?
$policy->readyThresholds($now);           // [attempts => DateTimeImmutable] — тот же
                                          // вопрос в виде границ для фильтра хранилища
```

### Использование InMemoryStorage в тестах

```php
use Rasuvaeff\Outbox\InMemoryStorage;

$storage = new InMemoryStorage();
$storage->save($message);

$pending = $storage->findPending();
$storage->count();
$storage->clear();
```

Оно следует тому же контракту, что и хранилище в базе: записи воркера только
обновляют строки, токены захвата (`claim-1`, `claim-2`, … — прогоны
воспроизводимы), устаревшие захваты, очистка. Реализует
`ManageableStorageInterface`.

## Справочник по API

### Outbox

| Метод | Описание |
|---|---|
| `__construct(storage, clock, idGenerator?)` | Основная точка входа |
| `record(type, payload, aggregateId?, id?, priority = 0)` | Создаёт и сохраняет сообщение, возвращает `OutboxMessage`. `priority`: больше — раньше в claim, см. [Приоритет сообщений](#приоритет-сообщений). Вызывать внутри бизнес-транзакции |
| `recordMany(list<OutboxMessageDraft>)` | То же для нескольких сообщений: одно чтение часов, один `saveBatch()`. Только новые сообщения. Возвращает `list<OutboxMessage>` в заданном порядке; `[]` ничего не трогает |
| `requeueFailed(types = [], limit = 1000)` | Возвращает `Failed`-сообщения в `Pending` с обнулёнными попытками через `ManageableStorageInterface`; возвращает число сдвинутых. `LogicException`, если хранилище его не реализует |

### OutboxMessageDraft

| Свойство | Описание |
|---|---|
| `type`, `payload`, `aggregateId?`, `id?`, `priority = 0` | То, что принимает `record()`; `type` и `id` не могут быть пустыми. Потребляется `recordMany()` |

### StorageInterface

| Метод | Описание |
|---|---|
| `save(message)` | Записывает: вставляет или заменяет строку с тем же id и сбрасывает её захват. Обязан коммититься вместе с бизнес-записью — см. [Транзакционная гарантия](#транзакционная-гарантия). Не для воркеров |
| `saveBatch(messages)` | Записывает несколько новых сообщений за минимум записей по контракту `save()`. Повтор id — ошибка бэкенда. Пустой список — no-op |
| `claimReady(now, readyThresholds, maxAttempts, types = [], limit = 1000)` | **Атомарно** переводит до `limit` сообщений из `Pending` в `Processing` и возвращает их с токеном захвата: сначала больший `priority`, затем более старые. Берёт сообщение, если попыток не было, последняя была не позже `readyThreshold` или уже потрачено `maxAttempts` попыток. Его использует `Processor`; безопасен для параллельных воркеров |
| `release(message)` | Захваченное → `Pending` с попытками из переданной копии. Только обновление, с проверкой токена; `false`, если захват потерян |
| `markPublished(message)` | Окончательный успех. Только обновление, без проверки токена |
| `markPublishedBatch(messages)` | `markPublished()` для каждого сообщения за минимум записей. Пустой список — no-op |
| `markFailed(message)` | Окончательная неудача. Только обновление, с проверкой токена; `false`, если захват потерян или сообщение уже `Published`/`Failed` |
| `findPending(types = [], limit = 1000)` | Список `Pending` только для чтения. Без атомарности: для дашбордов, не для воркеров |
| `getById(id)` | `?OutboxMessage` |

`types` фильтрует по типу сообщения (пусто = все), так несколько потребителей
делят один outbox. `claimReady()` отдаёт сообщение ровно одному вызывающему,
поэтому наборы типов независимых потребителей не должны пересекаться — иначе
каждое сообщение получит только тот воркер, который захватил его первым.

### ManageableStorageInterface

Расширяет `StorageInterface` — см. [Эксплуатация outbox](#эксплуатация-outbox).

| Метод | Описание |
|---|---|
| `stats()` | Снимок `OutboxStats` |
| `findFailed(types = [], limit = 1000)` | Сообщения `Failed` в порядке захвата |
| `requeue(message)` | `Failed` → `Pending` со сбросом попыток (`OutboxMessage::withAttemptsReset()`). Возвращает `false` и ничего не трогает, если хранилище уже не держит сообщение как `Failed` |
| `findStaleClaims(claimedBefore, limit = 1000)` | Сообщения `Processing`, захваченные раньше порога или без записанного времени захвата |
| `releaseStaleClaims(claimedBefore, limit = 1000)` | Возвращает их в `Pending`, не тратя попытку; возвращает количество |
| `deleteByStatus(status, olderThan?)` | Удаляет сообщения в статусе, при желании только созданные раньше `olderThan`; возвращает количество |
| `deleteByAggregate(aggregateIds, types = [])` | Удаляет все сообщения агрегатов в любом статусе; пустой список ничего не удаляет; возвращает количество |

### OutboxStats

| Свойство/Метод | Описание |
|---|---|
| `$pending`, `$processing`, `$published`, `$failed` | Счётчики; каждый неотрицательный |
| `$oldestPendingCreatedAt` | `?DateTimeImmutable`; `null`, когда ничего не ожидает |
| `total()` | Сумма четырёх счётчиков |
| `countOf(status)` | Счётчик для case `OutboxStatus` |
| `oldestPendingAgeSeconds(now)` | Секунды с создания самого старого ожидающего сообщения, никогда не отрицательно; `null` без timestamp |

### OutboxMessage

| Метод | Описание |
|---|---|
| `create(type, payload, aggregateId?, createdAt?, id?, priority = 0)` | Фабрика с авто-генерируемым ID |
| `getId()` | ID сообщения: переданный в `record()` или 32 hex-символа от генератора по умолчанию |
| `getType()` | Тип сообщения |
| `getPayload()` | Сырая строка payload |
| `getStatus()` | Enum `OutboxStatus` |
| `getCreatedAt()` | `DateTimeImmutable` |
| `getAttempts()` | Количество попыток публикации |
| `getLastAttemptAt()` | `?DateTimeImmutable` |
| `getAggregateId()` | `?string` |
| `getPriority()` | `int`, по умолчанию 0; больше — раньше в claim. Сохраняется всеми `with*()` |
| `withStatus(status)` | Возвращает новый экземпляр со статусом |
| `withAttempt(at)` | Возвращает новый экземпляр с инкрементированными attempts и timestamp |
| `withAttemptsReset()` | Возвращает новый экземпляр как никогда не пытавшийся: `Pending`, ноль попыток, без последней попытки и без токена захвата. То, что сохраняет requeue |
| `getClaimToken()` | `?string`: токен захвата, под которым выдана эта копия; `null` для незахваченной. Сохраняется в `withStatus()` и `withAttempt()`; не сериализуется |
| `withClaimToken(token)` | Для реализаций хранилища: ставит токен на копию, выданную `claimReady()` |

### MessageIdGeneratorInterface

| Реализация | Что выдаёт |
|---|---|
| `RandomHexIdGenerator` (по умолчанию) | 32 hex-символа, 128 случайных бит |
| собственная | что угодно непустое; `id` в DB-адаптере — `VARCHAR(255)` |

### OutboxStatus

| Case | Значение | Смысл |
|---|---|---|
| `Pending` | `'pending'` | Ожидает публикации, включая повторы с `attempts > 0` |
| `Processing` | `'processing'` | Захвачено воркером; другой воркер его не возьмёт |
| `Published` | `'published'` | Терминальный успех |
| `Failed` | `'failed'` | Терминальная неудача: повторы исчерпаны или паблишер объявил сбой терминальным. Сдвигается только requeue |

### RetryPolicy

| Метод | Описание |
|---|---|
| `__construct(maxAttempts, delaySeconds)` | По умолчанию: 3 попытки, задержка 60 с |
| `shouldRetry(message)` | Проверяет количество попыток |
| `isReadyForRetry(message, now)` | Проверяет попытки + истечение задержки |
| `readyThresholds(now)` | `[1 => now - delaySeconds]`: та же проверка в виде границ по числу попыток, по которым может фильтровать хранилище. Питает `StorageInterface::claimReady()` |

### Processor

| Метод | Описание |
|---|---|
| `__construct(storage, publisher, retryPolicy, clock, batchSize, logger, types)` | Batch по умолчанию: 100. `types` (`?list<string>`, по умолчанию `null` = все типы; `[]` = ни одного) ограничивает, что забирает этот процессор — см. [Общее хранилище для нескольких потребителей](#общее-хранилище-для-нескольких-потребителей) |
| `process()` | Возвращает `ProcessingResult` |

### PublishException

| Метод | Описание |
|---|---|
| `__construct(message, outboxMessage, code = 0, previous = null, terminal = false)` | То, что паблишер бросает при сбое доставки; повторяется по `RetryPolicy` |
| `terminal(message, outboxMessage, code = 0, previous = null)` | Статическая фабрика для сбоя, который повтор не исправит; `Processor` сразу помечает сообщение `Failed` |
| `getOutboxMessage()`, `isTerminal()` | Аксессоры |

### ProcessingResult

| Свойство/Метод | Описание |
|---|---|
| `$published` | Количество успешно опубликованных сообщений |
| `$failed` | Количество сбоев публикации в этом запуске плюс сообщения, заклеймленные с исчерпанными попытками |
| `$skipped` | Количество захваченных сообщений, не готовых к повтору. `0` с хранилищем, которое применяет задержку в самом захвате |
| `total()` | Сумма всех счётчиков |

### Serializer

`Serializer` реализует `SerializerInterface` — точку расширения, через которую
storage-backend или транспорт переносит сообщение через границу в виде строки.
Подставьте свою реализацию для другого формата; интерфейс — это контракт,
`Serializer` — JSON по умолчанию.

| Метод | Описание |
|---|---|
| `serialize(message)` | Сообщение в JSON |
| `deserialize(data)` | JSON в сообщение |

`deserialize()` отвергает любой некорректный вход через
`InvalidArgumentException` — отсутствующие поля, неверные типы, неизвестный
статус, непарсящуюся или пустую дату. Вызывающему, который ловит «плохой вход»,
не нужно дополнительно ловить `ValueError` или `DateMalformedStringException` от
поля, которое парсер забыл проверить.

## Безопасность

- Реализации хранилища должны использовать параметризованные запросы для всех пользовательских значений.
- Payload сообщения сохраняется как есть; при необходимости валидируйте перед сохранением.

## Примеры

Полные примеры использования — в [examples/](examples/).

## Разработка

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` и `make mutation` поднимают `pcov` внутри контейнера
`composer:2`, потому что в базовом образе нет драйвера покрытия.

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
