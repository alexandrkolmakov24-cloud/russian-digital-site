# RCB AI — Cron scripts

CLI-скрипты для фоновой обработки очереди уведомлений и очистки старых данных.

## Скрипты

### retry-notifications.php

Обрабатывает очередь уведомлений: берёт `pending`/`retry` записи из `NOTIFICATIONS_DIR`,
загружает данные лида из `LEADS_DIR`, отправляет сообщение менеджеру через Telegram Bot API
и помечает результат (`sent` или `failed` с retry по backoff 30s/60s/120s/300s/600s).

Лимит: 10 уведомлений за запуск (защита от таймаута cron).

**Cron-запись — каждая минута:**

```
* * * * * php /path/to/site/cron/retry-notifications.php >> /path/to/site/rcb-ai/logs/cron.log 2>&1
```

### cleanup.php

Удаляет старые данные во всех storage-директориях:

- Диалоги и карточки клиентов старше `CONVERSATION_TTL` (по умолч. 7 дней)
- Уведомления `sent`/`failed` старше `NOTIFICATION_RETENTION` (30 дней)
- Логи старше 30 дней
- Кеш идемпотентности (`req_*`) старше 1 часа
- Резервные копии лидов (`*.bak`) и CSV-экспорты старше 30 дней

**Cron-запись — ежедневно в 3:00:**

```
0 3 * * * php /path/to/site/cron/cleanup.php >> /path/to/site/rcb-ai/logs/cron.log 2>&1
```

## Безопасность

- Оба скрипта проверяют `php_sapi_name() === 'cli'` — недоступны через веб (вернут 403).
- State-переходы очереди (`pending` → `sending` → `sent`/`failed`) выполняются через
  `Storage::writeJsonLocked()` под `LOCK_EX` — безопасно для параллельного запуска.
- Bot token никогда не попадает в логи и в сообщения об ошибках.

## Конфигурация

Перед включением cron убедитесь, что в `rcb-ai/config.php` заполнены:

```php
const TG_BOT_TOKEN = '123456:ABC-DEF...';  // от @BotFather
const TG_CHAT_ID   = '123456789';          // от @userinfobot
```

Если `TG_BOT_TOKEN` или `TG_CHAT_ID` пустые — `retry-notifications.php` завершается
с информативным сообщением и не падает (exit 0), а уведомления копятся в очереди
`pending` до момента настройки.

## Ручной запуск (для проверки)

```bash
php /path/to/site/cron/retry-notifications.php
php /path/to/site/cron/cleanup.php
```

Вывод: `[2026-12-05 12:00:00] Processed: 3, Sent: 2, Failed: 1` (для retry-notifications)
или `[2026-12-05 03:00:00] Cleaned 42 files: ...` (для cleanup).
