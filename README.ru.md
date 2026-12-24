# Componenta CQRS Queue

[English documentation](README.md)

Мост между командами Componenta CQRS и Componenta Queue. Продюсер преобразует явно зарегистрированную команду в неизменяемое сообщение. Консьюмер сначала проверяет alias, версию схемы и разрешённый контекст, затем синхронно выполняет обычную CQRS-шину. Доставка, lease, устойчивые повторы и хранение ошибок остаются обязанностью очереди.

## Требования и статус выпуска

Пакет требует 64-битный PHP `^8.5.13`, `componenta/cqrs:^5.0.1`, `componenta/queue:^1.1` и `componenta/reflection:^3.1.2`. Установка доступна через Packagist.

```sh
composer require componenta/cqrs-queue:^1.1
```

Reflection проверяет типы параметров конструктора при кодировании и декодировании. Мост не зависит напрямую от App, DI-контейнера, ORM, сериализатора, Console и прежних пакетов транспорта. Адаптер хранения, `queue-app` и `queue-console` подключаются в приложении.

## Явная регистрация команды

Регистрация связывает точный класс команды с публичным alias/schema, назначением и кодеком тела. Внешний формат сообщения и ограничения размера обрабатывает `MessageCodecInterface` адаптера очереди. Имя PHP-класса из входящего сообщения никогда не используется для выбора или загрузки команды.

```php
use Componenta\CQRS\Queue\CallbackCommandCodec;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\Queue\MessageType;

final readonly class WelcomeMember
{
    public function __construct(public string $memberId) {}
}

$commands = new CommandRegistry([
    new CommandRegistration(
        WelcomeMember::class,
        new MessageType('member.welcome', 1),
        'welcome',
        new CallbackCommandCodec(
            static fn (WelcomeMember $command): string => $command->memberId,
            static function (string $body): WelcomeMember {
                if ($body === '') {
                    throw new InvalidCommandPayloadException('A member ID is required.');
                }
                return new WelcomeMember($body);
            },
        ),
        new ContextHeaders(['tenant' => 'tenant', 'trace_id' => 'trace']),
        delayMilliseconds: 0,
    ),
]);
```

Реестр отклоняет повторную регистрацию класса и пары alias/schema. Сопоставление классов точное: подклассы не наследуют маршрут автоматически; результат декодирования тоже должен иметь зарегистрированный класс. Одновременно зарегистрировать один DTO-класс для schema 1 и schema 2 нельзя. Используйте отдельные версионные DTO и регистрации либо явную миграцию с опустошением старой очереди. Проверка класса из доверенной конфигурации может вызывать autoload приложения.

`CallbackCommandCodec` связывает кодирование и декодирование одного типа команды. Укажите класс команды в параметре кодирующего callback и в возвращаемом типе декодирующего callback, чтобы статический анализ проверял оба вызова.

Кодек должен проверить тело до создания команды. Для ожидаемого неверного payload бросайте `InvalidCommandPayloadException`: консьюмер преобразует эту ошибку декодирования в `PermanentMessageException`. Неожиданные ошибки кодека и исключения бизнес-обработчика передаются без подмены. Область перехвата ограничена декодированием, поэтому одноимённое исключение из бизнес-обработчика не ошибочно классифицируется как дефект формата.

## Продюсер и консьюмер

Подключите `EnqueueMiddleware` к настоящей CQRS-шине с её обычным синхронным terminal handler. Назначение — метка уже настроенного publisher, а не строка подключения.

```php
use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Worker;

// $terminal — обычный CQRS OperationHandlerInterface приложения.
// $queue — настроенный адаптер; $wireCodec — кодек его сообщений.
$bus = new CommandBus($terminal, [
    new EnqueueMiddleware($commands, ['welcome' => $queue->publisher()]),
]);
$operation = $bus->dispatch(new WelcomeMember('member-42'), [
    'tenant' => 'example',
    'trace_id' => 'trace-123',
]);

$receiver = $queue->receiver();
try {
    $worker = new Worker(
        $receiver,
        $wireCodec,
        new QueueCommandHandler($bus, $commands, 'welcome'),
        new NoRetryPolicy(),
    );
    $result = $worker->processOne();
} finally {
    $receiver->close();
}
```

[examples/basic.php](examples/basic.php) — полностью запускаемый пример с настоящим CQRS `HandleCommandHandler` и in-memory адаптером. Команда запуска: `php examples/basic.php`. Эффект в памяти демонстрирует API; такая память не обеспечивает production durability или устойчивую бизнес-идемпотентность.

После публикации возвращается операция с исходным ID, `ExecutionMode::ASYNC` и отсутствующим результатом. Это подтверждение публикации по контракту выбранного publisher, а не завершения бизнес-команды. Незарегистрированные команды идут в синхронный terminal без изменения. `QueryBus` не перехватывается; запросы сохраняют синхронный результат. API для queued queries, reply-to или RPC нет.

Атрибут `EnqueueMiddleware::ATTR_DELAY_MILLISECONDS` задаёт задержку конкретного dispatch неотрицательным целым числом; иначе действует задержка регистрации. Доверенный код может передать `EnqueueMiddleware::ATTR_EXECUTION_MODE => ExecutionMode::SYNC`. Строка и enum старого transport-пакета не принимаются.

Консьюмер всегда устанавливает этот типизированный синхронный режим локально. Через транспортный контекст его передать нельзя. Поэтому один bus можно использовать на обеих сторонах без повторной постановки полученной команды в очередь. Синхронный pipeline должен бросить исключение либо вернуть операцию с ненулевым `OperationResult`. Обычный `HandleCommandHandler` выполняет это требование и при `null`/`void` результате бизнес-обработчика. Незавершённая операция считается ошибкой; сообщение не подтверждается.

После обычного вызова `dispatch()` через мост метод `EnqueueMiddleware::isAsync($operation)` проверяет асинхронный режим и отсутствие результата. У отправителя `$operation->isCompleted` остаётся равным `false` даже после обработки сообщения. Воркер выполняет отдельную операцию и получает исходный ID в `QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID`.

При использовании `componenta/cqrs-app` импортируйте `Componenta\CQRS\Queue\Attribute\Async` и добавьте `#[Async('member.welcome', destination: 'welcome')]` к команде в каталогах поиска классов. Передайте `CommandRegistry` из контейнера в `EnqueueMiddleware` и `QueueCommandHandler`. Атрибут также принимает `schemaVersion`, `delayMilliseconds` и идентификатор сервиса кодека, например `codec: WelcomeCodec::class`. Сначала CQRS App выбирает явно заданный кодек. По умолчанию для `ActorAwareInterface` используется кодек актора, для остальных команд — JSON.

При работе без CQRS App передайте кодек и нужные правила переноса контекста в `CommandRegistration::fromAttribute()` напрямую. Этот метод не обращается к DI.

`JsonCommandCodec` привязывается к одному классу команды, который можно
восстановить через конструктор. Для команд с actor используйте
`ActorAwareCommandCodec` из CQRS Policy. Он загружает актуального actor по UUID,
после чего команда проходит обычную проверку прав.

Каждое поле JSON поддерживает до 64 вложенных массивов. Оболочка сообщения в этот предел не входит. Для полей объектов `self` и `parent` разрешаются в классе, объявившем конструктор, в том числе при его наследовании.

## Контекст и идентичность

До вызова кодека команды консьюмер проверяет точную пару alias/schema, назначение регистрации, источник доставки и **весь контекст моста**. Заголовок версии — `cqrs-format: 1`. Настройка `ContextHeaders(['tenant' => 'tenant'])` разрешает только строковый атрибут `tenant`, отображаемый в `cqrs-context-tenant`. Отсутствующее значение остаётся отсутствующим. Имена атрибутов с `__`, повторяющиеся заголовки в конфигурации, нестроковые значения и некорректный UTF-8 отклоняются. Суффиксы заголовков — ASCII-идентификаторы в нижнем регистре, начинающиеся с буквы.

`ContextHeaders(['tenant' => 'tenant'], jsonAttributes: ['input' => 'input'])`
выбирает `cqrs-format: 2` и сохраняет JSON-типы атрибута `input`. Обе стороны
должны использовать одинаковую настройку. Для смены формата используйте новое
назначение или дождитесь обработки сообщений в действующей очереди.

Любой неизвестный `cqrs-*` заголовок отклоняется, включая поддельные runtime-поля. Остальные заголовки очереди не превращаются в CQRS-атрибуты. Автоматической сериализации всех attributes, результата, receipt, контейнера, сервисов или credentials нет. Разрешённая метка tenant не заменяет авторизацию: приложение должно проверить производителя и право на действие до бизнес-эффекта.

Четвёртый аргумент `QueueCommandHandler` задаёт доверенные локальные attributes. Они имеют приоритет над одноимённым транспортным контекстом. Исходный ID, processing context и режим выполнения зарезервированы мостом. Массивы конфигурации копируются, в том числе без сохранения внешних ссылок на элементы верхнего уровня; переданные сервисные объекты не клонируются. Их жизненный цикл и scope на сообщение организует приложение.

| Значение | Назначение |
| --- | --- |
| `Message::id` | ID исходной операции продюсера; сохраняется при доставке, retry и восстановлении публикации. |
| `QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID` | Тот же исходный ID в attributes операции консьюмера. |
| ID операции консьюмера | Новый ID выполнения, созданный настоящей CQRS operation factory при каждом dispatch. |
| `QueueCommandHandler::ATTR_PROCESSING_CONTEXT` | Метаданные текущей доставки и ограниченная необязательная lease capability; методов ack/fail/settlement нет. |

Мост не восстанавливает старую операцию и не создаёт собственный генератор UUID. Новыми execution ID и timestamps управляет CQRS factory; счётчиками retry/delivery — очередь.

## Восстановление неопределённой публикации

Повторный `dispatch()` создаёт новый ID, поэтому это уже другая публикация. Для восстановления `PublicationException` сохраняет точное неизменяемое `originalMessage`, исходную задержку, назначение, классифицированный `outcome` и исходную ошибку publisher в `getPrevious()`.

```php
use Componenta\CQRS\Queue\Exception\PublicationException;

try {
    $bus->dispatch(new WelcomeMember('member-42'), ['tenant' => 'example']);
} catch (PublicationException $failure) {
    // После решения приложения о восстановлении используйте ту же публикацию.
    $publishers[$failure->destination]->publish(
        $failure->originalMessage,
        $failure->delayMilliseconds,
    );
}
```

Это способ восстановления, а не автоматический retry loop. `NotApplied` означает известное отсутствие эффекта попытки публикации; `Indeterminate` допускает, что сообщение уже принято. Известный transport outcome сохраняется. Неожиданная ошибка publisher считается неопределённой. Отказы валидации, capability и конфликта классифицируются как неприменённые. Ошибки подготовки до вызова publisher передаются напрямую: попытки публикации ещё не было.

Возвращаемая асинхронная операция подготавливается до вызова publisher. Если пользовательская реализация `OperationInterface` выбрасывает исключение при создании производной операции, публикация не происходит. После успешной публикации middleware только возвращает уже подготовленную операцию.

Повтор того же ID опирается на контракт идентичности и срок хранения дедупликации адаптера. Сохраните body, headers, type и исходный delay; не заменяйте конфликт новым ID. Это не даёт exactly-once для произвольных внешних эффектов: бизнес-обработчику нужна собственная идемпотентность в границах его эффекта.

## Повторы, scope и миграция

Политику устойчивых повторов задавайте в Queue `Worker`. Владельцы redelivery — worker и устойчивый адаптер. Не умножайте эти повторы неограниченным локальным retry middleware в CQRS. Обработчик моста сам не подтверждает, не отклоняет, не продлевает lease и не публикует замену сообщения. Ошибки обработки и неопределённость settlement сохраняет Queue Worker по своему контракту.

`queue-app` может создавать scope для `QueueCommandHandler`; `queue-console` — управлять worker и durable failure operations. Мост от них не зависит. Source/prepared/warmed композиции приложения должны собирать одинаковые явные регистрации и доверенные middleware.

Разверните отправителей и воркеры Queue на новых назначениях. Остановите
публикацию в прежние назначения `cqrs-transport` и оставьте их воркеры до конца
обработки готовых, отложенных и уже полученных сообщений. Разберите или
выгрузите сохранённые ошибки, затем отключите прежние воркеры и хранилища.
Для новой схемы нужен совместимый зарегистрированный декодер либо отдельная
миграция. Неизвестная версия считается постоянной ошибкой сообщения.

## Проверка

[Фикстура разработки](integration/development/README.md) содержит стабильные ограничения зависимостей и команды CI. В [docs/verification.md](docs/verification.md) записаны фактические RED→GREEN циклы, версии зависимостей и небольшие CPU-бенчмарки. Тесты используют реальные CQRS buses и Queue Worker, включая неопределённую публикацию, идентичность retry, отклонение контекста до декодирования, обычные queries и сохранение исходных ошибок.
