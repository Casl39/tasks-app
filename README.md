# Tasks API

REST API задач на Laravel 13: MySQL, Redis-кэш, авторизация токеном (Sanctum). Сервисы в отдельных контейнерах: `app` (PHP-FPM), `nginx`, `db` (MySQL 8), `redis`.

## Требования

Docker и Docker Compose.

## Запуск

```bash
git clone https://github.com/Casl39/tasks-app.git
cd tasks-app
sh setup.sh
```

`setup.sh` создаёт `.env`, прописывает ваш uid/gid (чтобы не было проблем с правами на `storage/`) и запускает `docker compose up -d --build`.
При первом старте контейнер `app` сам: ставит зависимости, генерирует `APP_KEY`, создаёт нужные папки, выполняет миграции и сидер.
Это занимает около минуты: `docker compose logs -f app`, готово, когда появится `ready to handle connections`.

Приложение: <http://localhost:8080>

Без скрипта достаточно `cp .env.example .env && docker compose up -d --build` (uid по умолчанию 1000).

Тестовые данные (сидер): пользователь `test@example.com` / `password` и 4 задачи (id 1 `todo`, 2 `in_progress`, 3 `done`, 4 просроченная `todo`).
Сбросить данные: `docker compose exec app php artisan migrate:fresh --seed && docker compose exec app php artisan cache:clear`.

## Авторизация

`PATCH /api/tasks/{id}/status` требует токена. Остальные эндпоинты открыты.

```bash
curl -X POST -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"test@example.com","password":"password"}' http://localhost:8080/api/login
# {"token":"1|..."}
```

Далее заголовок `Authorization: Bearer <token>`. Без токена ответ 401. Логин ограничен 5 попытками в минуту.

## API

Все запросы с `Accept: application/json`.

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

Требует токен. Тело `{"status":"in_progress"}`. Ответ 200 (задача), 401 (нет токена), 404, 422 (неверный статус или недопустимый переход). После успешной смены кэш задачи сбрасывается.

## Правила

| Из | Разрешено в |
|---|---|
| `todo` | `in_progress` |
| `in_progress` | `todo`, `done` |
| `done` | `in_progress` |

Остальные переходы, включая переход в тот же статус, дают 422. `status` хранится как enum в миграции.

`deadline_status` вычисляется на лету (не колонка в БД): `overdue`: дедлайн в прошлом; `due_soon`: до дедлайна меньше 24 часов; иначе `on_track`. Для `done` всегда `on_track`. Фильтр по `deadline_status` в списке реализован теми же правилами в SQL (`Task::scopeFilterDeadlineStatus`). Время в UTC.

## Кэш

Redis, ключ `task:{id}`, TTL 60 секунд, только для `GET /api/tasks/{id}`, поле `cached` показывает источник ответа. Сбрасывается после успешного PATCH. `deadline_status` в кэше может отставать до 60 секунд.

```bash
docker compose exec redis redis-cli -n 1 KEYS '*'
```

## Тесты

```bash
docker compose exec app php artisan test
```
Используют SQLite в памяти и array-кэш, рабочую БД не трогают. Покрыто: кэш и TTL, сброс кэша, `deadline_status`, переходы, 404, 422, доступ без токена, логин, создание, список, фильтры, пагинация.

## Postman

Import → `postman/tasks-app.postman_collection.json`. Перед прогоном: `docker compose exec app php artisan migrate:fresh --seed && docker compose exec app php artisan cache:clear`. Запросы идут по порядку (они меняют данные), токен сохраняется скриптом первого запроса.

## Допущения

- `deadline_status` вычисляемое поле; enum в миграции задан для `status`.
- Пароли в `docker-compose.yml`, `.env.example` и сидере учебные. `APP_DEBUG=true` только для локальной работы.
