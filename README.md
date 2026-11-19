# Tasks API

REST API задач на Laravel 13: MySQL, Redis (кэш и очередь), авторизация токеном (Sanctum), фоновая отметка просроченных задач. Сервисы в отдельных Docker-контейнерах: `app` (PHP-FPM), `nginx`, `db` (MySQL 8), `redis`, `queue` (воркер очереди), `scheduler` (крон).

## Требования

Docker и Docker Compose.

## Запуск

```bash
git clone https://github.com/Casl39/tasks-app.git
cd tasks-app
sh setup.sh
```

`setup.sh` создаёт `.env`, прописывает ваш uid/gid (чтобы не было проблем с правами на `storage/`) и запускает `docker compose up -d --build`.
При первом старте контейнер `app` сам: ставит зависимости, генерирует `APP_KEY`, создаёт нужные папки, выполняет миграции и сидер. Контейнеры `queue` и `scheduler` стартуют после того, как `app` готов.
Это занимает около минуты: `docker compose logs -f app`, готово, когда появится `ready to handle connections`.

Приложение: <http://localhost:8080>

Без скрипта достаточно `cp .env.example .env && docker compose up -d --build` (uid по умолчанию 1000).

Тестовые данные (сидер): пользователь `test@example.com` / `password` и 4 задачи (id 1 `todo`, 2 `in_progress`, 3 `done`, 4 просроченная `todo`).
Сбросить данные: `docker compose exec app php artisan migrate:fresh --seed && docker compose exec app php artisan cache:clear`.

## Контейнеры

| Сервис | Назначение |
|---|---|
| `app` | PHP-FPM, Laravel |
| `nginx` | веб-сервер, порт 8080 |
| `db` | MySQL 8 |
| `redis` | кэш, очередь, счётчики rate limit |
| `queue` | `php artisan queue:work redis`: выполняет задания из очереди |
| `scheduler` | `php artisan schedule:work`: каждую минуту запускает расписание (аналог cron) |

После изменения PHP-кода воркер очереди нужно перезапустить: `docker compose restart queue scheduler` (он держит код в памяти).

## Redis

Redis хранит данные в оперативной памяти по ключам, поэтому работает очень быстро, и умеет сам удалять ключи по TTL. В проекте он используется для:

- **кэша** задач (`CACHE_STORE=redis`, база Redis №1);
- **очереди** заданий (`QUEUE_CONNECTION=redis`, база №0, список `queues:default`);
- счётчиков **rate limit** логина (через кэш).

Клиент: `predis` (чистый PHP, расширение не нужно). Ключи имеют префикс Laravel, например `laravel-database-queues:default`.

```bash
docker compose exec redis redis-cli -n 0 KEYS '*'         # очередь
docker compose exec redis redis-cli -n 1 KEYS '*'         # кэш
docker compose exec redis redis-cli -n 0 LLEN laravel-database-queues:default   # заданий ждёт
```

## Просроченные задачи (очередь + крон)

1. `scheduler` каждую минуту запускает команду `php artisan tasks:mark-overdue` (расписание в `routes/console.php`).
2. Команда находит задачи, у которых дедлайн прошёл, статус не `done` и записи ещё нет, и ставит для каждой задание `RecordOverdueTask` в очередь Redis.
3. Воркер `queue` выполняет задание и пишет строку в таблицу `overdue_tasks` (`task_id` уникален, `deadline`, `created_at`).

Защита от дублей: задание уникально по id задачи (`ShouldBeUnique`), в БД стоит `unique(task_id)`, а перед записью задание перепроверяет задачу (её могли завершить или перенести дедлайн). Запись появляется один раз; если задачу потом перенести на будущее, запись остаётся как история.

Запустить вручную и посмотреть результат:
```bash
docker compose exec app php artisan tasks:mark-overdue
docker compose exec db mysql -u man -p Spider -e "SELECT * FROM overdue_tasks;"   # пароль 142536
```

Увидеть задание в очереди: остановить воркер (`docker compose stop queue`), запустить команду, проверить `LLEN` (см. выше), затем `docker compose start queue`.

## Авторизация

`PATCH /api/tasks/{id}/status` требует токена. Остальные эндпоинты открыты.

```bash
curl -X POST -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"test@example.com","password":"password"}' http://localhost:8080/api/login
# {"token":"1|..."}
```

Далее заголовок `Authorization: Bearer <token>`. Без токена ответ 401.

**Rate limit логина:** не больше 5 попыток в минуту на пару email + IP (лимитер `login` в `AppServiceProvider`). 6-я попытка получает `429 Too Many Attempts` и заголовок `Retry-After`.

## API

Все запросы с `Accept: application/json`. Задачи в ответах формирует `App\Http\Resources\TaskResource`: одна задача приходит без обёртки, список `GET /api/tasks` в виде `data`, `links`, `meta`.

### GET /api/tasks

Список с пагинацией и фильтрами (сортировка по id).

| Параметр | Значения |
|---|---|
| `status` | `todo`, `in_progress`, `done` |
| `deadline_status` | `overdue`, `due_soon`, `on_track` |
| `per_page` | 1-100, по умолчанию 15 |
| `page` | номер страницы |

```bash
curl -H "Accept: application/json" "http://localhost:8080/api/tasks?status=todo&deadline_status=overdue&per_page=10"
```
Ответ 200: `data` (задачи), `links`, `meta`. Неверный параметр: 422.

### POST /api/tasks

```bash
curl -X POST -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"title":"New task","description":"optional","deadline":"2030-01-01T10:00:00Z"}' http://localhost:8080/api/tasks
```
`title` обязателен, `deadline` обязателен и не в прошлом (время в UTC). Статус всегда `todo`, переданный клиентом игнорируется. Ответ 201, ошибки валидации 422. POST токеном не закрыт (в задании защищён только PATCH).

### GET /api/tasks/{id}

Задача с `deadline_status` и `cached`. Ответ 200 или 404.

```json
{
  "id": 1, "title": "Todo task", "description": null, "status": "todo",
  "deadline": "2026-11-06T09:54:25.000000Z",
  "created_at": "2026-11-03T09:54:25.000000Z",
  "updated_at": "2026-11-03T09:54:25.000000Z",
  "deadline_status": "on_track",
  "cached": false
}
```

### PATCH /api/tasks/{id}/status

Требует токен. Тело `{"status":"in_progress"}`. Ответ 200 (задача в формате `TaskResource`), 401 (нет токена), 404, 422 (неверный статус или недопустимый переход). После успешной смены кэш задачи сбрасывается.

## Правила

| Из | Разрешено в |
|---|---|
| `todo` | `in_progress` |
| `in_progress` | `todo`, `done` |
| `done` | `in_progress` |

Остальные переходы, включая переход в тот же статус, дают 422. `status` хранится как enum в миграции.

`deadline_status` вычисляется на лету (не колонка в БД): `overdue`: дедлайн в прошлом; `due_soon`: до дедлайна меньше 24 часов; иначе `on_track`. Для `done` всегда `on_track`. Фильтр по `deadline_status` в списке реализован теми же правилами в SQL (`Task::scopeFilterDeadlineStatus`). Время в UTC.

## Кэш задачи

Redis, ключ `task:{id}`, TTL 60 секунд, только для `GET /api/tasks/{id}`. В кэше лежит массив из `TaskResource`, поле `cached` добавляется при ответе. Сбрасывается после успешного PATCH. `deadline_status` в кэше может отставать до 60 секунд.

## Тесты

```bash
docker compose exec app php artisan test
```
Используют SQLite в памяти, array-кэш и sync-очередь, рабочие MySQL и Redis не трогают. Покрыто: кэш и TTL, сброс кэша, `deadline_status`, переходы, 404, 422, 401, логин и rate limit, создание, список, фильтры, пагинация, формат `TaskResource`, команда `tasks:mark-overdue`, задание очереди (идемпотентность), расписание.

## Postman

Import → `postman/tasks-app.postman_collection.json`. Перед прогоном: `docker compose exec app php artisan migrate:fresh --seed && docker compose exec app php artisan cache:clear`. Запросы идут по порядку (они меняют данные), токен сохраняется скриптом первого запроса. Не гоняйте коллекцию чаще 5 раз в минуту (лимит логина).

## Допущения

- `deadline_status` вычисляемое поле; enum в миграции задан для `status`.
- «Перевод в overdue» реализован как запись в `overdue_tasks`: в таблице `tasks` колонки overdue нет.
- Пароли в `docker-compose.yml`, `.env.example` и сидере учебные. `APP_DEBUG=true` только для локальной работы.
