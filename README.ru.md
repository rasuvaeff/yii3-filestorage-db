# rasuvaeff/yii3-filestorage-db

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/yii3-filestorage-db/v)](https://packagist.org/packages/rasuvaeff/yii3-filestorage-db)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/yii3-filestorage-db/downloads)](https://packagist.org/packages/rasuvaeff/yii3-filestorage-db)
[![Build](https://github.com/rasuvaeff/yii3-filestorage-db/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/yii3-filestorage-db/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/yii3-filestorage-db/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/yii3-filestorage-db/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/yii3-filestorage-db/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/yii3-filestorage-db/php)](https://packagist.org/packages/rasuvaeff/yii3-filestorage-db)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)
[English version](README.md)

Половина семейства [`rasuvaeff/yii3-filestorage`](https://github.com/rasuvaeff/yii3-filestorage),
отвечающая за метаданные: записи о файлах в таблице БД, опциональный тенантный
scope, который нельзя отключить ни из одного кода, и реестр, делающий удаление
дедуплицированных байт безопасным.

> Используете AI-ассистента? [llms.txt](llms.txt) — компактный справочник по API, который можно отдать модели.
> Проекты с Composer-плагином [llm/skills](https://github.com/roxblnfk/skills) получают skill пакета в `.agents/skills/` автоматически при установке.

## Требования

- PHP 8.3+
- `ext-json`
- `rasuvaeff/yii3-filestorage` ^1.0
- `yiisoft/db` ^2.0 и драйвер одной из поддерживаемых баз данных
- `symfony/console` ^6.4 || ^7.0 || ^8.0, `psr/http-factory` ^1.0 и
  `psr/http-message` ^2.0 — для `filestorage:deduplicate`, которая читает
  объекты обратно через хранилище
- `yiisoft/db-migration` ^2.1 — **не** `^2.0`, см. [Миграции](#миграции)

Поддерживаемые базы данных — закрытый список, те движки, на которых
интеграционный набор идёт при каждой сборке:

| База данных | Минимум | Драйвер | Почему такой минимум |
|---|---|---|---|
| SQLite | 3 | `yiisoft/db-sqlite` | — |
| MySQL | 8.0.17 | `yiisoft/db-mysql` | `utf8mb4_0900_bin` — бинарная NO PAD collation, нужная колонке тенанта; на более старом сервере миграция отказывается работать |
| MariaDB | 10.4 | `yiisoft/db-mysql` | Минимум самого драйвера; `utf8mb4_nopad_bin` и формат строк `DYNAMIC` по умолчанию появились раньше (10.2.2) |
| PostgreSQL | 9 (минимум драйвера) | `yiisoft/db-pgsql` | — |

CI гоняет MySQL 8.4, MariaDB 11.8 и PostgreSQL 17. Остальные драйверы
`yiisoft/db` (Oracle, SQL Server) не поддерживаются: охранные условия реестра,
точные сравнения и миграции написаны и проверены для этих четырёх.

## Установка

```bash
composer require rasuvaeff/yii3-filestorage-db
```

Пакет биндит `RepositoryInterface`, `MaintenanceRepositoryInterface`,
`ScopedFileResolverInterface` и `BlobLedgerInterface`, а также `DbRepository` и
`DbBlobLedger` по классу. Ядро биндит фасад — этот пакет его не трогает.
`BlobLedgerInterface` резолвит `filestorage:gc` ядра; дедуплицирующее хранилище
и `filestorage:deduplicate` получают `DbBlobLedger::class` — поэтому
перепривязка `BlobLedgerInterface` (например, декоратором) меняет только `gc`.
`StoreInterface` вы биндите сами — локальный `FileSystemStore` или
`rasuvaeff/yii3-filestorage-flysystem` для S3 и подобных.

## Миграции

Регистрация по namespace:

```php
// config/common/di/db-migration.php
use Yiisoft\Db\Migration\Service\MigrationService;

return [
    MigrationService::class => [
        'setSourceNamespaces()' => [['Rasuvaeff\\Yii3FilestorageDb\\Migration']],
    ],
];
```

```bash
./yii migrate:up
```

Три таблицы: `filestorage_file`, `filestorage_blob` и
`filestorage_blob_reservation`, индекс на `filestorage_file`
`(store_name, relative_path)` для зачистки сирот (`M261127000000…`, добавлен в
0.3.0 — существующая установка получит его при следующем `migrate:up`). На
MySQL он индексирует первые 191 символ пути, на PostgreSQL использует
`varchar_pattern_ops`, чтобы `LIKE 'dir/%'` мог по нему идти. MySQL 8 строит его
без блокировки записи; на PostgreSQL обычный `CREATE INDEX` блокирует запись на
время построения, поэтому для большой нагруженной таблицы создайте его заранее:
`CREATE INDEX CONCURRENTLY idx_filestorage_file_store_path ON filestorage_file
(store_name, relative_path varchar_pattern_ops)` — миграция использует
`IF NOT EXISTS` и тогда только отметит себя применённой.

`M261128000000…` (0.4.0) переводит `filestorage_file.scope_id` в бинарную NO
PAD collation на MySQL и MariaDB, чьи collation по умолчанию считают `Acme`,
`acme` и `Acmé` одним тенантом: `utf8mb4_0900_bin` на MySQL 8.0.17+,
`utf8mb4_nopad_bin` на MariaDB. Не `utf8mb4_bin` — она PAD SPACE и сделала бы
`acme ` и `acme` одним тенантом, чего дефолт MySQL 8 никогда не делал. В MySQL
старше 8.0.17 такой collation нет, и миграция там бросает исключение. Сравнение
только становится строже, поэтому на существующих строках миграция упасть не
может; на SQLite и PostgreSQL она ничего не делает. На MySQL и MariaDB она
пересобирает таблицу и на это время блокирует запись в неё — см.
[UPGRADE.md](UPGRADE.md).

`M261226000000…` (0.4.1) расширяет `filestorage_file.description` и `metadata`
с `TEXT` до `LONGTEXT` на MySQL и MariaDB. `TEXT` там заканчивается на 65 535
байтах: более длинное описание или документ метаданных в строгом режиме
отклонялись ошибкой 1406 (MariaDB сообщает 1366, если не поместившаяся часть
многобайтовая), а вне его обрезались, тогда как PostgreSQL и SQLite сохраняли
значение целиком. Колонку, которую вы уже расширили, миграция не трогает, на
PostgreSQL и SQLite она ничего не делает. Таблица пересобирается один раз, и на
это время запись в неё блокируется — см. [UPGRADE.md](UPGRADE.md). Код от
миграции не зависит: таблица без неё продолжает работать, с прежним пределом.

> **`yiisoft/db-migration` ^2.1 — жёсткое требование.** На 2.0.x ровно эта
> регистрация молча не находила ничего: резолв namespace принимал *соседний*
> namespace за родительский, попадал в каталог пакета-ядра, а `migrate:up`
> печатал «up-to-date», возвращал 0 и не создавал ни одной таблицы. В 2.1.0
> фикс есть ([#350](https://github.com/yiisoft/db-migration/pull/350)), и
> интеграционный набор этого пакета прогоняет рецепт выше на каждой сборке CI,
> а не верит ему на слово.

## Конфигурация

```php
// config/common/params.php
return [
    'rasuvaeff/yii3-filestorage-db' => [
        'fileTable' => 'filestorage_file',
        'blobTable' => 'filestorage_blob',
        'blobReservationTable' => 'filestorage_blob_reservation',
        'tablePrefix' => '',
        'globalMaintenanceAccess' => false,
        'deduplication' => [
            'scope' => 'tenant-group',       // tenant-group | tenant | global
            'maxBytes' => 104_857_600,       // положительное число байт или null — без предела
            'reservationTtl' => 'PT15M',     // ISO 8601, положительная
            'deleteGracePeriod' => 'PT1H',   // ISO 8601, положительная
        ],
    ],
];
```

Префикс подставляется ко всем трём именам. Имена валидируются типизированными
VO — `FileTableName`, `BlobTableName`, `BlobReservationTableName`, — которые
миграции резолвят из контейнера, поэтому схема и запросы не могут разойтись в
имени. `globalMaintenanceAccess` — opt-in для обслуживания, описанный в
разделе [Тенантный scope](#тенантный-scope). `deduplication` — единственный
источник настроек дедупликации, его читают и живой путь, и
`filestorage:deduplicate` — см. [Как включить](#как-включить).

## Тенантный scope

Забиндите `FileScopeProviderInterface` — и каждый запрос пакета получит
предикат по `scope_id`. Не биндите — установка однотенантная: ни предиката, ни
накладных расходов. Колонка сравнивается побайтно, на MySQL и MariaDB тоже —
регистр, акценты и хвостовые пробелы значимы: `Acme`, `acme` и `acme ` — три
тенанта. Миграция `M261128…` даёт `scope_id` бинарную NO PAD collation
(`utf8mb4_0900_bin` на MySQL 8.0.17+, `utf8mb4_nopad_bin` на MariaDB; более
старый MySQL получает отказ, см. [UPGRADE.md](UPGRADE.md)).

```php
// config/common/di/filestorage.php
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;

return [
    FileScopeProviderInterface::class => static fn (TenantContext $tenants): FileScopeProviderInterface
        => new class ($tenants) implements FileScopeProviderInterface {
            public function __construct(private TenantContext $tenants) {}

            public function currentScopeId(): ?string
            {
                return $this->tenants->currentId();
            }
        },
];
```

Что такое тенант, знает только ваше приложение — `rasuvaeff/yii3-tenancy`,
сессия, поддомен, — поэтому пакет не может забиндить это за вас, не ошибившись
в каждой установке, где сделано иначе.

**Привязанный провайдер, вернувший `null`, получает отказ, а не исполнение.**
Привязан — значит, установка мультитенантная, и null там — тенант, который не
определился: анонимный маршрут, сбой поиска, задача, запущенная без контекста.
Все методы `DbRepository`, `DeduplicatingStorage::add()` и
`filestorage:deduplicate` тогда бросают `MissingScopeException` (команда —
завершается с ошибкой), а не снимают предикат. До 0.4.0 предикат там молча
снимался, и `find()`/`remove()` доставали строки всех тенантов.

**Глобальный доступ — явный opt-in и только для обслуживания.** Команды ядра
`filestorage:gc`, `stat`, `verify` и `backfill-hash` (и
`filestorage:images:warm` из `-images`) читают через
`MaintenanceRepositoryInterface`, поэтому мультитенантная cron-задача, где
тенант не определился, падает, пока её точка входа не оставит провайдер
непривязанным или не включит `globalMaintenanceAccess` — см.
[UPGRADE.md](UPGRADE.md):

```php
// config/console/params.php
return [
    'rasuvaeff/yii3-filestorage-db' => ['globalMaintenanceAccess' => true],
];
```

Тогда null-scope означает «все тенанты» для чтения, обновления и удаления
(новой строке тенант всё равно нужен) — но только через два ключа, которые
резолвят эти команды: `MaintenanceRepositoryInterface` и `BlobLedgerInterface`
(`gc` освобождает просроченные строки через реестр). `RepositoryInterface`,
`DbRepository`, `DbBlobLedger` и дедуплицирующее хранилище по-прежнему
отказывают. Поэтому консольные params — безопасное место для флага: Yii3 делит
их между всеми консольными процессами, включая воркеры очередей, и воркер без
тенанта по-прежнему получает `MissingScopeException`, а не строки всех
тенантов. Собрать `DbRepository(allowGlobalAccess: true)` вручную — тот же
opt-in, но без этой ограды.

> **При `globalMaintenanceAccess` DI-идентификаторы
> `MaintenanceRepositoryInterface` и `BlobLedgerInterface` видят всех
> тенантов.** Они существуют для команд обслуживания ядра. Код приложения,
> который выполняется в контейнере с этим флагом, — ваша консольная команда
> или задача очереди — обязан инжектить `DbRepository` и `DbBlobLedger` (или
> `RepositoryInterface`): они по-прежнему отказывают тенанту, который не
> определился. Инжект одного из двух идентификаторов обслуживания читает,
> изменяет и освобождает там файлы чужих тенантов.

**Для определившегося тенанта метода, обходящего предикат, нет.** Ни для
скачивания, ни для обслуживания. У подписанной загрузки нет окружающего
тенанта — в этом и смысл подписи, — а соблазнительный обходной путь (поиск по
id с отключённым фильтром) читает любой файл, чей id утёк. Вместо этого —
`ScopedFileResolverInterface`: scope был аутентифицирован при выпуске токена,
едет внутри HMAC и сверяется вторым предикатом.

```php
$file = $resolver->findInScope($payload->fileId, $payload->scopeId);
```

`null` — это scope, а не его отсутствие: он матчится в `scope_id IS NULL`,
именно это лежит в строках приложения без тенантов. Токен без scope никогда не
становится wildcard — резолвер и репозиторий согласны, что null не означает
«все тенанты», если этого не сказал opt-in обслуживания.

## Дедупликация

Двое загрузили один и тот же файл. Один объект на диске, две строки в БД — и
объект не должен исчезнуть, когда исчезнет первая строка.
`BlobLedgerInterface` координирует это; данный пакет — транзакционная
реализация.

```php
$blob = BlobId::create('upload', $contentAddressedPath);

$reservation = $ledger->reserve($blob, $sha256, $size, $expiresAt);  // занять ключ
$store->putIfAbsent($upload, $blob->object, $mediaType);              // опубликовать байты
$ledger->commit($reservation, $file, $deleteAfter);                   // строка + ссылка, одна транзакция
```

При любом сбое между шагами — `release($reservation, $deleteAfter)`. Удаление —
`releaseFile($fileId, $deleteAfter)`.

| Правило | Почему |
|---|---|
| Разделяемые байты **никогда** не удаляются внутри запроса | Удалённый в запросе объект — это тот, который какой-то параллельный add уже решил переиспользовать. Последнее освобождение только помечает blob как `pending_delete` |
| Удаляет только сборщик и только под lease | Эксклюзивный и истекающий, поэтому воркер, умерший в середине удаления, восстанавливается следующим, перехватившим lease, а не блокирует навсегда |
| Каждая проверка — в том же операторе, который действует | `SELECT`, а потом `UPDATE` — это два момента с зазором, и в зазоре закоммиченная строка начинает указывать на удалённые байты |
| Владение — это `BlobId`, а не хеш содержимого | Хеш одинаков для разных хранилищ, групп и тенантов, поэтому счётчик по хешу позволяет одному тенанту удалить то, что читает другой |
| Колонки `reference_count` нет | Ссылка — это и есть строка файла с этим `blob_id`, а проверки спрашивают `NOT EXISTS`. Счётчик — второй источник истины, который может разойтись с первым, и любая защита от underflow ловит расхождение уже постфактум |

Состояния: `writing`, `active`, `pending_delete`, `deleting`. Писатель
присоединяется к любому. Blob в `deleting` с ещё живым lease отвечает
`BlobBusyException` — повторите после истечения lease; после этого писатель
забирает blob себе (сборщик, умерший под lease, больше не блокирует содержимое
до следующего `gc`, а его устаревший `completeDeletion()` получает отказ).
`commit()` не активирует blob, который сборщик захватил после присоединения.
Строка, которую `commit()` переносит на другой content-ключ, планирует к сборке
покинутый blob — на тот `$deleteAfter`, который передал вызывающий: своей паузы
у реестра нет.

Проход сборки — это `filestorage:gc` (ядро). Используйте его, не пишите свой.
Если всё же пишете, порядок такой: **карантин → `completeDeletion()` → purge,
либо restore при отказе**. Удаление объекта до `completeDeletion()` — та самая
гонка, ради которой в ядре 0.9 появился карантин: сборщик, у которого
перехватили lease, удаляет байты, только что заново опубликованные писателем, а
отказ приходит уже после удаления.

```php
$ledger->expireReservations($now, $deleteAfter);         // сначала смести брошенных писателей

while ($lease = $ledger->claimForDeletion($now, $now->add($leaseTtl))) {
    try {
        // null, если ни одного члена blob уже не было
        $entry = $store->quarantine($store->layout()->deletion($lease->blob->object), $now);
    } catch (StoreException|\InvalidArgumentException) {
        // InvalidArgumentException: раскладка отказала ключу — ошибка
        // конфигурации, которая тоже не должна обрывать прогон
        $ledger->abandonDeletion($lease, $retryAfter);   // backoff, строка остаётся

        continue;
    }

    if ($ledger->completeDeletion($lease)) {             // откажет, если blob ожил
        if ($entry !== null) {
            $store->purge($entry);
        }
    } elseif ($entry !== null) {
        $store->restore($entry);                         // сохранит повторную публикацию писателя
    }
}
```

### Как включить

Протокол выше исполняет за вас `DeduplicatingStorage`. Пакет его **не** биндит:
замена `StorageInterface` — решение корневого приложения, потому что этим
ключом владеет ядро, а два vendor-пакета на один ключ — это `Duplicate key`
`yiisoft/config` by design. Поэтому включает приложение:

```php
// config/common/di/filestorage.php
use Rasuvaeff\Yii3Filestorage\StorageInterface;
use Rasuvaeff\Yii3FilestorageDb\DedupScope;
use Rasuvaeff\Yii3FilestorageDb\DeduplicatingStorageFactory;

return [
    StorageInterface::class => static fn (
        DeduplicatingStorageFactory $factory,
    ): StorageInterface => $factory->create(),
];
```

Область, предел размера и обе паузы берутся из params `deduplication` выше —
это один объект `DedupSettings`, который `config/di.php` передаёт и фабрике, и
`filestorage:deduplicate`, так что перенос существующих строк не может идти с
другими значениями, чем загрузки. `maxBytes` — размер, выше которого загрузка
сохраняет уникальный объект (`null` — без предела), `reservationTtl` — сколько
незавершённая запись удерживает свой blob, `deleteGracePeriod` — сколько blob
без ссылок ждёт сборщика; держите `gc.gracePeriod` ядра не меньше него.
Значение, которого никто не мог иметь в виду, — нулевая пауза, предел `0`,
ключ с опечаткой — это `InvalidConfigException` в момент резолва настроек:
при нулевой паузе «запланирован» и «можно собирать» — один момент, и писатель,
присоединяющийся к blob, теряющему последнюю ссылку, гоняется со сборщиком, а
не опережает его.

`create()` принимает три необязательных переопределения, по умолчанию null:
`create(?DedupScope $scope, ?string $storeName, ?string $defaultGroup)` — другая
граница разделения, чем настроенная (то же значение передайте в
`filestorage:deduplicate --scope`), другое хранилище вместо хранилища по
умолчанию, другая группа для `add()` без группы.

Это переопределение направляет `StorageInterface` на фасад, который *строит*
фабрика, — значит, сама фабрика не может запрашивать `StorageInterface`, чтобы
получить обычный: ей вернули бы объект, который она в этот момент и собирает.
Она запрашивает у ядра `Storage::class` — конкретный идентификатор, который ядро
биндит рядом с интерфейсом именно ради этого, начиная с 0.1.1. Настраивать
нечего, и то же правило действует для любого декоратора, который вы напишете сами.

`add()` без группы уходит туда же, куда его отправил бы фасад ядра:
в `params['rasuvaeff/yii3-filestorage']['defaultGroup']`, который конфигурация
этого пакета передаёт фабрике. `defaultGroup`, переданный в `create()`, важнее;
фабрика, собранная вручную, принимает группу своим аргументом `defaultGroup`, а
без него возвращается к `common`.

`create()` отклоняет четыре конфигурации, которые иначе тихо теряют данные, и
говорит, что делать вместо: хранилище без `ContentAddressableStoreInterface`;
реестр на соединении, отличном от репозитория, — из-за чего `commit()` становится двумя
транзакциями вместо одной, и падение между ними оставляет строку без ссылки либо
ссылку без строки; content-ключи, которые раскладка хранилища не умеет удалять
по одному (`LayoutCompatibility` ядра, см. ниже); и — при привязанном
`FileScopeProviderInterface` и области, отличной от `Global`, — генератор
ключей, выбрасывающий арендатора из ключа: он разделил бы байты между
арендаторами в области, которая обещает этого не делать. Последние две проверяет
сам конструктор `DeduplicatingStorage`, так что хранилище, собранное без
фабрики, получает тот же отказ (`InvalidConfigException`).

**Изоляция на MySQL и MariaDB.** Реестр читает строку blob и затем обновляет её
под guard, который перепроверяет строку, поэтому свои транзакции он выполняет
как `READ COMMITTED` на драйвере MySQL, каким бы ни был уровень сессии. Под
REPEATABLE READ MariaDB 11.6.2+ с `innodb_snapshot_isolation=ON` (её дефолт)
отвечает на такой `UPDATE` ошибкой 1020 «Record has changed since last read»,
если другое соединение изменило строку в промежутке, — две одновременные
загрузки одного файла или удаление файла во время загрузки тех же байтов.
Внутри транзакции, которую открыли вы, уровень задать нельзя (`yiisoft/db`
задаёт его только для внешней транзакции): там ошибка 1020 приходит как
`LedgerException` с названной причиной — `AddException`/`FileNotRemovedException` из
`DeduplicatingStorage`, — и вы повторяете свою транзакцию или открываете её с
`READ COMMITTED`. PostgreSQL и так по умолчанию `READ COMMITTED`; SQLite не
трогается. Кто убирает держателя blob, блокирует его строку до конца транзакции:
из двух одновременных удалений второе видит первое и планирует удаление blob.
Чтобы это работало внутри вашей транзакции, открывайте её с `READ COMMITTED`: под
REPEATABLE READ PostgreSQL и после ожидания отвечает из старого снимка. Запись под `READ COMMITTED` требует `binlog_format` `ROW` или
`MIXED` (дефолты MySQL и MariaDB), а не `STATEMENT`.

Ключ содержимого строит `ContentAddressedKeyGeneratorInterface` ядра
(`Sha256KeyGenerator`, если ничего не привязано), и он получает расширение
*определённого* медиатипа через `ExtensionMap` ядра — тот же, с теми же
`extensionOverrides`, что именует уникальные файлы. `Sha256KeyGenerator` его
игнорирует, так что существующие ключи не сдвигаются. Для плоского дерева вида
`sha/ab/cd/<sha>.<ext>` привяжите `FlatSha256KeyGenerator` ядра и дайте
хранилищу `FlatSiblingLayout` — **оба, всегда**. С `DirectoryLayout` по
умолчанию собранный blob унёс бы весь каталог `ab/cd/`, а с ним и все blob'ы с
теми же первыми четырьмя hex-символами, поэтому `create()` и
`filestorage:deduplicate` проверяют пару через
`LayoutCompatibility::assertContentKeys()` ядра и отклоняют несовпадение
(`InvalidConfigException`) до того, как что-либо записано:

```php
use Rasuvaeff\Yii3Filestorage\Path\ContentAddressedKeyGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Path\FlatSha256KeyGenerator;

return [
    ContentAddressedKeyGeneratorInterface::class => FlatSha256KeyGenerator::class,
];
```

С ядра 0.10 локальные хранилища — `FileSystemStore` и `PublicFileSystemStore` —
content-addressable, и `create()` принимает их тоже. Однотенантный сайт с одним
плоским пулом внутри web-root:

```php
use Rasuvaeff\Yii3Filestorage\Path\FlatSha256KeyGenerator;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\FileSystemStore;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\PublicFileSystemStore;
use Rasuvaeff\Yii3Filestorage\Store\Layout\FlatSiblingLayout;

$store = new PublicFileSystemStore(
    new FileSystemStore(
        name: 'public',
        rootPath: '/app/public/uploads',
        streamFactory: $streams,
        quarantinePath: '/app/runtime/quarantine',
        layout: new FlatSiblingLayout(),
        ownedPrefixes: ['blobs', 'avatars'],
    ),
    baseUrl: '/uploads',
    webRoot: '/app/public',
);
// привязан как ContentAddressedKeyGeneratorInterface: ключи вида blobs/ab/cd/<sha>.<ext>
$keys = new FlatSha256KeyGenerator(prefix: 'blobs');
```

Префикс заменяет область целиком, вместе с арендатором, — поэтому при
привязанном `FileScopeProviderInterface` он отклоняется (см. таблицу ниже).

`filestorage:deduplicate` берёт тот же генератор и тот же `ExtensionMap` и
выводит расширение из медиатипа, записанного в строке, — определённого при
добавлении файла, — так что мигрированная строка ложится ровно туда, куда лёг бы
живой `add()` тех же байт.

Для потребителя не меняется ничего. `add()` по-прежнему возвращает `File` со
своим id, группой, описанием и метаданными; просто две загрузки одинаковых байт
указывают на один объект. Выше `deduplication.maxBytes` загрузка молча уходит на
уникальный путь: ключ содержимого *и есть* хеш, его нельзя выбрать, не прочитав
тело целиком, а такое второе чтение того не стоит. Загрузка остаётся в
хранилище дедупликации, и `remove()` удаляет её байты — ровно как базовый
фасад; разделяемые байты удаляет только сборщик. Тело без объявленной длины
при хешировании тоже останавливается на `maxBytes` группы — с тем же
`UploadSizeException`, что у базового фасада.

**`add()` может бросить `BlobBusyException`.** Так бывает, когда то же
содержимое загружают, пока `filestorage:gc` удаляет именно этот blob. Строка не
сохранена, и сам пакет не повторяет: сколько запросу можно ждать, решает
приложение. Обычно сборщик держит blob лишь на время переноса объекта в
карантин, поэтому хватает нескольких коротких попыток. Если сборщик упал, blob
занят до истечения lease (5 минут у `filestorage:gc`): ограничьте число попыток
и попросите клиента повторить позже, в терминах HTTP — `503`.

```php
for ($attempt = 1; ; ++$attempt) {
    try {
        $file = $storage->add($upload(), groupName: 'photos'); // замыкание: каждый раз новый Upload
        break;
    } catch (BlobBusyException $busy) {
        if ($attempt === 5) {
            throw $busy;
        }

        usleep(200_000);
    }
}
```

**Ссылки, выпущенные вне запроса тенанта.** При включённой дедупликации
`StorageInterface` резолвится в `DeduplicatingStorage`, который реализует
`ProxyUrlAwareStorageInterface` ядра: `$storage->withProxyUrls($urls->forScope($tenantId))->urlFor($file)`
(`HmacProxyUrlGenerator::forScope()` из `-web`) возвращает тот же декоратор над
базовым фасадом, выпускающим ссылки через закреплённый генератор, — ledger,
хранилище и ключи общие. Вызов передаётся обёрнутому фасаду, поэтому тот тоже
должен реализовывать `ProxyUrlAwareStorageInterface` — `Storage` ядра его
реализует, и ваш собственный декоратор между ними тоже может; иначе —
`InvalidConfigException` с именем класса, а не ссылка через незакреплённый
генератор.

**Что бросает `remove()`.** `false`, когда такого файла не было.
`FileNotRemovedException` ядра, когда не удалено ничего: освобождение не
удалось, строка и её байты на месте. `RemoveException` — только вторая
половина: строка удалена, а объект строки уникального пути удалить не удалось,
он остаётся сиротой для `filestorage:gc --orphans`. Освобождение может пройти,
хотя и завершилось ошибкой, — когда потерялся только ответ на COMMIT, — поэтому
строка читается ещё раз. Если не читается и она, сбой базы доходит до вас как есть.

### Чего она не делает

| Ожидание | На деле | Вместо этого |
|---|---|---|
| Существующие адреса `blobs/ab/cd/<sha>.<ext>` сохраняются в multi-tenant установке | `new FlatSha256KeyGenerator(prefix: 'blobs')` заменяет префикс `sha/<tenant>/<group>`, а с ним и арендатора — при привязанном провайдере это отклоняется, если область не `Global` | Однотенантная установка (провайдер не привязан): генератор с префиксом и `FlatSiblingLayout`. Иначе — генератор, сохраняющий арендатора в ключе |
| Принять объекты, уже лежащие на своём content-ключе, без копирования | Команды `filestorage:adopt` нет; `filestorage:deduplicate` читает, хеширует и заново публикует каждую строку | `filestorage:deduplicate`; либо своя команда поверх `BlobLedgerInterface` — `reserve()`, затем `commit()` со строкой, — если SHA-256 и размер каждого объекта уже известны |
| Одинаковые байты делятся между группами | `TenantGroup` по умолчанию кладёт группу в ключ | `DedupScope::Global` (или `Tenant`), см. ниже |

### Насколько широко разделяются байты

`DedupScope` — это выбор по безопасности, а не регулятор «место/CPU»:

| Scope | Пул | Когда |
|---|---|---|
| `TenantGroup` *(по умолчанию)* | на тенанта и группу | Всегда безопасно. Единственный подходящий для недоверенных тенантов |
| `Tenant` | на тенанта | Группы одного тенанта делятся между собой, тенанты — нет |
| `Global` | всё вместе | Экономит больше всего и **раскрывает факт существования контента между тенантами** |

Раскрытие реальное: загружающий узнаёт по времени записи и по не сдвинувшейся
квоте, существовало ли ровно это содержимое раньше. Между собственными файлами
тенанта это не говорит ничего нового. Между тенантами — это оракул: загрузи
подозреваемый документ и посмотри, был ли он «уже здесь».

### Включение на уже существующих данных

`filestorage:backfill-hash` (ядро) считает хэши целостности и на этом
останавливается — она сознательно не делает вид, что существующие случайные пути
стали общими. Переносит их `filestorage:deduplicate` из этого пакета:

```bash
./yii filestorage:deduplicate                      # отчёт, ничего не меняет
./yii filestorage:deduplicate --apply --limit=500
./yii filestorage:deduplicate --apply --limit=500 --after=<последний напечатанный id>
./yii filestorage:gc --orphans --apply             # забрать то, на что строки указывали раньше
```

| Опция | По умолчанию | Примечания |
|---|---|---|
| `--apply` | выкл | Без неё ничего не пишется |
| `--scope` | параметр `deduplication.scope` | **Обязан быть** областью, с которой работает хранилище, — значение по умолчанию ею и является. Передавайте его, только если приложение переопределяет область в `create()`; расхождение уводит каждую перенесённую строку на ключ, к которому ни одна будущая загрузка не присоединится |
| `--store` | хранилище по умолчанию | Должно реализовывать `ContentAddressableStoreInterface`, иначе команда откажется до первого чтения |
| `--after` / `--limit` | — / 1000 | Курсор и размер пачки. Команда печатает последний достигнутый id. `--limit` — положительное целое число |
| `--max-bytes` | параметр `deduplication.maxBytes` | Строки крупнее сохраняют свой уникальный объект — ровно как поступил бы живой `add()`. Положительное целое число; «без предела» — это `maxBytes => null` в params, а не значение опции |

`--limit` и `--max-bytes` означают то же, что в командах ядра: положительное
целое число. `0`, отрицательное число и всё, что числом не является (`100MB`),
отклоняются с `--<option> must be a positive whole number` до чтения первой
строки — ноль раньше снимал предел у одной опции и означал «одна строка» у
другой.

На каждую строку: прочитать объект, посчитать хэш, зарезервировать
content-ключ, опубликовать через `putIfAbsent()` и перенаправить строку в той же
транзакции, что записывает ссылку, — тот же протокол, что и у живого `add()`,
поэтому падение в любой точке оставляет либо старую строку, либо новую, но не
строку в никуда. Приложение может работать дальше: меняются только колонки,
описывающие байты, поэтому сделанная тем временем правка остаётся, а строка,
удалённая или перенесённая после чтения, не возвращается, а проваливается
(`failed <id>: … was removed or moved while it was being migrated`). Приложение,
которое само сохраняет `File`, прочитанный до переноса, запишет старый путь
обратно; строка тогда остаётся при старом объекте, и следующий прогон перенесёт
её снова. Повторный
прогон по тому же диапазону — no-op: строка, уже стоящая на своём
content-ключе, распознаётся и пропускается. Прогон с другим ключом — другим
`--scope`, генератором ключей или `extensionOverrides` — переносит уже
разделённые строки ещё раз и планирует к сборке покинутый каждой
строкой blob, так что `filestorage:gc` заберёт его после паузы.

Чтение, вернувшее пустоту до конца объекта, — зависший источник — проваливает
эту строку (`failed <id>: …`) до того, как что-либо зарезервировано: строка
сохраняет свой объект, хэш и размер, а прогон идёт дальше, до итога и курсора
возобновления. Живой `add()` отвечает на то же условие исключением
`UploadFailedException` ядра — как есть и ничего не записав: там тело — это
загрузка клиента, здесь — объект, прочитанный обратно из хранилища.

**Старый объект остаётся на месте намеренно.** Он становится orphan в момент
перенаправления строки, и `filestorage:gc --orphans --apply` забирает его, когда
незавершённые чтения истекут. Удаление внутри миграции гонялось бы с читателями,
которые ещё держат старый путь.

**Область арендатора — окружающая.** Строки приходят из `DbRepository`, который
фильтрует по тому, что сообщает `FileScopeProviderInterface`, и content-ключ
подмешивает ту же область — поэтому multi-tenant установка запускает это по
разу на арендатора, устанавливая арендатора так же, как это делают остальные её
CLI-задачи. Действующая область печатается до начала работы, а привязанный
провайдер без тенанта получает отказ — даже при opt-in обслуживания, который
слил бы строки всех тенантов в один пул. Если провайдер **не** привязан, команда
не различает арендаторов, поэтому отказывается, пока хоть одна строка несёт
`scope_id`, — кроме `--scope=global`, который объединяет их намеренно.

**При аренде шаг уборки переезжает.** `filestorage:gc --orphans` отказывается
работать, пока привязан `FileScopeProviderInterface`: строки, отфильтрованные по
одному арендатору, не доказывают, что объект никому не нужен, и подметание
объявило бы orphan'ами объекты всех остальных арендаторов. Прогоняйте миграцию
по разу на арендатора, как выше, а подметание — **один раз**, из обслуживающей
точки входа, где провайдер областей не привязан. Команда говорит об этом в
завершающей строке, а не оставляет вас узнавать это на отказе.

## Обслуживание

`DbRepository` реализует `MaintenanceRepositoryInterface`, поэтому долгая
задача идёт страницами по id и продолжается с места остановки:

```php
$afterId = null;
do {
    $page = iterator_to_array($repository->files($afterId, limit: 500), false);
    foreach ($page as $file) {
        // …
        $afterId = $file->id;
    }
} while ($page !== []);
```

Курсор сохраняет тенантный предикат. Третий аргумент сужает обход до групп —
`files($afterId, 500, ['avatars', 'documents'])` это `group_name IN (...)`,
сравнение побайтное на любом движке; `null` — все группы, а пустой список — ни
одной строки, без единого запроса.

`DbRepository` реализует и `BatchRepositoryInterface` ядра:
`findMany(list<string> $ids): list<File>` читает страницу списка файлов одним
запросом на 500 id, со scope как у `find()` — id, которого нет, и id чужого
тенанта просто отсутствуют в ответе.

`referencedPaths($storeName, $directories)` — то, что `filestorage:gc --orphans`
спрашивает на каждой странице листинга: пути строк хранилища, лежащих в любом из
указанных каталогов. Это один параметризованный запрос на 200 каталогов
(`relative_path LIKE '<dir>/%' ESCAPE '!'` или равенство пути корневого уровня),
`_` и `%` в каталоге понимаются буквально — escape-символ объявлен в самом
операторе, поэтому режим MySQL `NO_BACKSLASH_ESCAPES` не превращает их обратно в
шаблоны, — а затем хранилище и каталог сравниваются точно в PHP — иначе collation MySQL по умолчанию ответил бы про `A/x` на вопрос о `a`.
Тенантный предикат сохраняется и здесь — ещё одна причина запускать зачистку из
точки входа без привязанного провайдера scope.

`findMany($ids)` читает пачку строк одним запросом на 500 id, со scope как у
`find()`; несуществующих id и id другого тенанта в результате просто нет.

`DbBlobLedger` реализует необязательный `BlobLedgerBatchLookupInterface` ядра:
`filestorage:gc` спрашивает его обо всех объектах страницы карантина одним
`findMany($blobs)` — один запрос на 500 blob'ов, строки blob'ов со счётчиками
ссылок и резерваций в коррелированных подзапросах — вместо трёх запросов на
объект. Ответ — тот же, что дал бы `find()` для каждого blob'а; неизвестных
blob'ов в нём нет.

## Формат хранения

| Решение | Почему |
|---|---|
| Метки времени — текст `Y-m-d\TH:i:s.uP`, нормализованный в UTC | Микросекунды сохраняются (обрезающая колонка сломала бы round-trip-контракт `File`), а реестр сравнивает дедлайны как строки — это совпадает с хронологическим порядком только если у всех строк одинаковое смещение |
| `metadata` — JSON в текстовой колонке | Форма — плоский `array<string, scalar\|null>`, внутрь никто не запрашивает, так что нативная JSON-колонка ничего не дала бы и стоила бы переносимости. На MySQL и MariaDB с 0.4.1 это `LONGTEXT`, как и `description`: обычный `TEXT` там заканчивается на 65 535 байтах |
| `save()` — scoped-update с фолбэком в insert, а не upsert | Upsert матчится только по primary key, поэтому чужая строка была бы молча перехвачена. Id неугадываемы, но «неугадываемо» — не граница |
| Id файла сравнивается побайтно на любом движке | Collation по умолчанию в MySQL и MariaDB не различают регистр и акценты (в MariaDB ещё и хвостовые пробелы), поэтому `find('ABC')` возвращал строку `abc`, `delete('ABC')` удалял её, а `save()` файла `ABC` перезаписывал её. Теперь каждый запрос, выбирающий строку по id, на драйвере MySQL добавляет `CAST(id AS BINARY) = :id` рядом с `id = :id`; обычный предикат по-прежнему идёт по primary key. Collation колонки не меняется — на неё ссылается `filestorage_attachment.file_id` |
| На MySQL и MariaDB два id, отличающиеся только регистром, не могут существовать одновременно | Primary key по-прежнему сравнивает по collation колонки. Сохранение `ABC` при существующем `abc` не трогает `abc` и бросает `Exception\FileIdConflictException` (`add()` оборачивает его в `AddException`) — то же исключение, что и для id, принадлежащего другому тенанту, с `IntegrityException` драйвера в качестве предыдущего. PostgreSQL и SQLite хранят оба. Встроенные генераторы id выдают UUID в нижнем регистре, так что столкнуться с этим может только собственный `IdGeneratorInterface` |
| Занятый id — это `FileIdConflictException`, и только он | `yiisoft/db` бросает один `IntegrityException` на любое ограничение. Дубликат primary key распознаётся по тому, что сообщает сам драйвер, — MySQL и MariaDB: код 1062 на ключе `PRIMARY`; PostgreSQL: SQLSTATE `23505` на ограничении `…_pkey`; SQLite: `UNIQUE constraint failed: <table>.id` — и переименовывается. Любое другое нарушение целостности (ваш уникальный индекс, NOT NULL-колонка) и любой другой сбой драйвера проходят без изменений |
| Сегмент тенанта в content-ключе — 32 hex-символа SHA-256 | `sha/<tenant>/<group>/…`: id тенанта хэшируется, потому что это может быть email или что угодно, чего путь не вместит, а два тенанта на одном сегменте делили бы один пул — поэтому это 128 бит хэша, под который нельзя подобрать значение. До 0.5.0 это были 16 символов xxh128; см. [UPGRADE.md](UPGRADE.md) |
| Битая строка — исключение, а не приведённый `File` | `InvalidFileRowException`. Приводить значения, пока `File::create()` не перестанет ругаться, — способ превратить повреждённую строку в правдоподобную запись, указывающую не на тот объект |
| Primary key блоба — `sha256(store:path)` | Уникальному индексу по паре нужен весь путь в 512 символов (префикс уникальность не обеспечит), а MySQL отказывает в таком ключе при формате строк `COMPACT`; производный ключ заставляет двух писателей, гоняющихся за одним блобом, столкнуться на primary key вместо создания двух строк на один объект |

## Примеры

Исполняемые, самодостаточные, сервер не нужен — см. [`examples/`](examples/).

## Разработка

PHP и Composer на хосте нет — всё через Docker.

```bash
make build            # validate, normalize, require-checker, cs, psalm, test
make test-integration # документированный рецепт миграций, исполняемый
make cs-fix
make mutation
make release-check
```

`make test-integration` гоняет SQLite. Тот же suite идёт на MySQL или
PostgreSQL, если `FILESTORAGE_TEST_DB` называет сервер (CI гоняет оба), —
случаи конкурентности реестра тогда идут через два серверных соединения, на
MySQL — под `NO_BACKSLASH_ESCAPES,ANSI_QUOTES`; образу нужны
`pdo_mysql`/`pdo_pgsql`, которых в `composer:2` нет:

```bash
docker run --rm --network host -v "$PWD":/app -w /app \
  -e FILESTORAGE_TEST_DB=mysql -e FILESTORAGE_TEST_MYSQL_PORT=3306 \
  <php-image-with-pdo_mysql-and-pdo_pgsql> vendor/bin/testo --suite=Integration
```

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
