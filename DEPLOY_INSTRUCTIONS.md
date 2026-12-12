# Инструкция по развёртыванию тестовой копии

## Что это

Тестовая копия сайта с подключённой базой `knowledge_test/` (45 файлов).
Рабочий сайт **не затронут**.

## Что изменено в тестовой копии

| Файл | Изменение |
|------|-----------|
| `rcb-ai/knowledge_loader.php` | `KNOWLEDGE_DIR` → `knowledge_test` (вместо `knowledge`) |
| `rcb-ai/config.php` | Пути к данным → `*-test` (изоляция от рабочих данных) |
| `.htaccess` | Запрет индексации + защита чувствительных файлов |
| `robots.txt` | `Disallow: /` |
| `rcb-ai/conversations-test/` | Изолированные тестовые диалоги |
| `rcb-ai/leads-test/` | Изолированные тестовые лиды |
| `rcb-ai/logs-test/` | Изолированные тестовые логи |

## Что НЕ изменено

- Cloudflare Worker — тот же
- `WORKER_URL`, `WORKER_SECRET` — те же
- `GEMINI_MODEL` — та же
- Модель AI — та же
- CRM база MySQL — та же (но тестовые лиды в `leads-test/`)
- Рабочая база `knowledge/` — не тронута

## Порядок развёртывания

### Шаг 1. Создайте тестовую папку на хостинге

В файловом менеджере SpaceWeb:
1. `public_html/` → создайте папку `test-alexander/`
2. Или используйте поддомен `test.русскийцифровой.рф`

### Шаг 2. Загрузите архив

1. Загрузите `test-site-alexander.zip` в `public_html/test-alexander/`
2. Распакуйте

### Шаг 3. Установите пароль на тестовую папку (опционально)

В `.htaccess` тестовой папки добавьте:
```
AuthType Basic
AuthName "Test Alexander"
AuthUserFile /home/infokontu2/.htpasswd
Require valid-user
```

Создайте `.htpasswd` через панель SpaceWeb или команду:
```bash
htpasswd -c /home/infokontu2/.htpasswd admin
```

### Шаг 4. Откройте тестовый сайт

```
https://русскийцифровой.рf/test-alexander/
```

или

```
https://test.русскийцифровой.рf/
```

### Шаг 5. Проверьте чат

1. Откройте чат — должен появиться Александр
2. Напишите «привет» — проверьте приветствие
3. Напишите «сколько стоит» — проверьте 4 тарифа
4. Проверьте логи: `rcb-ai/logs-test/knowledge_loader.log`

## Проверка работоспособности

| URL | Что проверить |
|-----|--------------|
| `/test-alexander/` | Сайт открывается |
| `/test-alexander/chat.php` | API отвечает |
| Чат на странице | Александр отвечает |
| `logs-test/knowledge_loader.log` | Файлы из knowledge_test загружаются |
| `logs-test/ai_engine.log` | Запросы к Gemini |

## Что тестировать

70 сценариев в файле `STAGE3_TEST_SCENARIOS.md`.

## Важно

- Тестовые данные изолированы: `conversations-test/`, `leads-test/`, `logs-test/`
- Рабочие данные не затронуты: `conversations/`, `leads/`, `logs/`
- Индексация запрещена: `robots.txt` + `X-Robots-Tag`
- Чувствительные файлы защищены `.htaccess`

## Откат

Просто удалите папку `test-alexander/` с хостинга. Рабочий сайт не затронут.
