# terms-sdk

HTTP-клиент и контракты шины универсального сервиса [Terms](../terms) (юридические документы, акцепты, пояснения). Пакет `intellect-web-development/terms-sdk`, namespace `IWD\TermsSdk\`.

Чеклист подключения продукта: корневой [`../terms/INTEGRATION.md`](../terms/INTEGRATION.md).

Коды документов и пояснений — произвольные строки `[a-z0-9_]{1,64}`: сервис кодов продукта не знает, список (enum) ведёт сам продукт. Клиент проверяет формат кода до отправки (`InvalidArgumentException`), потому что код попадает в путь запроса.

```php
$client = new TermsClient($httpClient, baseUrl: 'http://backend-terms.localhost', token: $personalJwt);

// Сид документов (идемпотентно по code + version)
$client->createDocument('privacy_policy', version: 1, name: 'Политика', description: null, link: 'https://…');

// Актуальные версии
$client->currentDocuments(['user_agreement', 'privacy_policy']);   // list<TermsDocument>

// Акцепт, отзыв, журнал: адресация по коду, действует актуальная версия
$client->accept(userId: 42, code: 'privacy_policy', userAgent: $ua, ip: $ip, expectedVersion: $shownVersion); // AcceptResult|null
$client->revoke(userId: 42, code: 'privacy_policy', userAgent: $ua, ip: $ip);   // RevokeResult|null
$client->history(userId: 42, code: 'privacy_policy');                            // DocumentHistory|null

// Проверка (feature-gate)
$check = $client->checkAcceptance(42, ['user_agreement', 'privacy_policy']);
$check->accepted;   // bool
$check->missing;    // list<MissingDocument>: code, name, reason (document_not_found | not_accepted)
$check->checkInfo;  // list<AcceptanceItem>: code, document, documentAcceptanceStatus|null

// Cron: один вызов вместо цикла по пользователям
$client->checkAcceptanceBatch(userIds: [1, 2, 3], codes: ['user_agreement']);    // array<int, bool>
```

Токен — персональный JWT системы (аудитория `terms`, scopes `terms:documents:{read,write}`), его выдаёт integration-registry. Сервис работает только с данными системы из claim `sub`.

С версии 3.1.0 передавайте именованный `expectedVersion` из решения пользователя. При 409 клиент бросает `IWD\TermsSdk\VersionConflictException`. Загрузите документы и запросите новое решение. Без номера доступен только переходный вызов `/accept` с привязкой на стороне Terms. Не повторяйте запрос без номера при ошибке нового маршрута.

Другие ответы 4xx/5xx и сбои транспорта пробрасываются исключениями Symfony HttpClient как есть. 404 превращается в `null` у `accept` без номера, `revoke`, `history` (нет документа с таким кодом). У `accept(..., expectedVersion:)` 404 даёт `null` только если Terms ответил, что документа нет. Если маршрута `/accept-versioned` нет, клиент пробрасывает `ClientExceptionInterface` и не вызывает старый `/accept`. У остальных методов 404 остаётся исключением `ClientExceptionInterface`. Пустой набор кодов в `checkAcceptance()` и `checkAcceptanceBatch()` даёт `InvalidArgumentException`; `currentDocuments([])` и `checkAcceptanceBatch([], …)` возвращают пустой результат без запроса.

## HTTP-контракт

Все пути под `/api/sdk/`, заголовок `Authorization: Bearer <JWT>`. Тела — JSON, даты — ISO 8601 (ATOM).

| Метод клиента | HTTP | Тело запроса | Ответ |
|---|---|---|---|
| `createDocument` | `POST /documents` | `code`, `version`, `name`, `description`, `link` | `Document` (201 — создан, 200 — уже был) |
| `currentDocuments` | `GET /documents/current?codes=a,b` | | `{"items": [Document]}`, несуществующие коды пропускаются |
| `accept` | `POST /users/{userId}/documents/{code}/accept-versioned` | `userAgent`, `ip`, `expectedVersion` | `{"document", "documentAcceptanceStatus", "alreadyAccepted"}`, 404 — нет документа |
| `revoke` | `POST /users/{userId}/documents/{code}/revoke` | `userAgent`, `ip` | `{"document", "documentAcceptanceStatus"}`, 404 — нет документа |
| `history` | `GET /users/{userId}/documents/{code}/history` | | `{"document", "actions": [Action]}`, 404 — нет документа |
| `checkAcceptance` | `GET /users/{userId}/documents/acceptance?codes=a,b` | | `{"userId", "accepted", "checkInfo": [{"code", "document", "documentAcceptanceStatus"\|null}], "missing": [{"code", "name"\|null, "reason"}]}` |
| `checkAcceptanceBatch` | `POST /documents/acceptance/batch` | `userIds[]`, `codes[]` | `{"items": [{"userId": int, "accepted": bool}]}` |

Вложенные формы (поля совпадают с Output-контрактами кабинета bond-screener):

- `Document`: `id` (string), `createdAt`, `updatedAt`, `name`, `description` (string\|null), `link`, `code`, `version` (int).
- `AcceptanceStatus` (`documentAcceptanceStatus`): `id` (string), `createdAt`, `updatedAt`, `userId` (int), `documentId` (int), `status`.
- `Action`: `id` (string), `createdAt`, `updatedAt`, `userId` (int), `datetime`, `type`, `userAgent`, `userIp`.

Семантика: акцепт идемпотентен (повтор принятого документа даёт `alreadyAccepted: true`); в `checkInfo` только найденные документы, а код без документа попадает в `missing` с `reason = document_not_found` (гейт остаётся закрытым).

## Enum'ы

| Enum | Значения | Где |
|---|---|---|
| `Status` | `accepted`, `revoked`, `not_accepted` | `DocumentAcceptanceStatus::$status` |
| `ActionType` | `acceptance`, `revocation` | `DocumentAction::$type` |
| `MissingReason` | `document_not_found`, `not_accepted` | `MissingDocument::$reason` |

У каждого есть `states()` — список значений для валидации.

## Шина

Сообщения Messenger (vhost `platform`). Terms событий наружу не публикует, классов `Event` нет.

| Класс | `serializedTypeName` | Exchange |
|-------|----------------------|----------|
| `Message\Command\AcceptVersionedDocumentsMessage` | `terms.command.acceptDocuments.v2` | `terms.commands` |
| `Message\Command\AcceptDocumentsMessage` (переходный) | `terms.command.acceptDocuments` | `terms.commands` |

Поля: `userId`, `userAgent`, `ip`, `codes` (list<string>, коды показанных документов), `integrationSystemCode` (APP_SLUG продукта, по нему сервис находит Customer).

В новом сообщении передавайте шестым аргументом `expectedVersions`, например `['privacy_policy' => 2]`. Сохраните карту в момент решения. Повторы отправляют тот же набор. Дождитесь подтверждения через `checkAcceptance` перед открытием доступа. Устаревшая команда не записывает ни одного согласия. Если версия изменилась или согласие отозвано, запросите решение заново.

Примеры wiring: [`examples/symfony/`](examples/symfony/).

Подключение: vcs-репозиторий в `composer.json` и зависимость `intellect-web-development/terms-sdk`. Path-репозиторий и копия в `packages/` не используются. В `symfony-skeleton` пакет по умолчанию не подключён.
