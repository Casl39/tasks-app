#!/bin/sh
# Подготавливает .env (с uid/gid текущего пользователя) и поднимает контейнеры.
set -e
[ -f .env ] || cp .env.example .env

set_var() {
    if grep -q "^$1=" .env; then
        sed -i "s/^$1=.*/$1=$2/" .env
    else
        echo "$1=$2" >> .env
    fi
}

set_var APP_UID "$(id -u)"
set_var APP_GID "$(id -g)"

docker compose up -d --build
echo "Первый запуск ставит зависимости и миграции: следите за 'docker compose logs -f app'."
echo "Готово, когда в логе появится 'ready to handle connections'. Адрес: http://localhost:8080"
