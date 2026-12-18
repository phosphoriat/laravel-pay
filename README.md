# Локальный запуск автотестов в Docker

Нужны Docker с поддержкой Linux-контейнеров и Docker Compose v2. Выполняйте команды из корня репозитория.

## Все тесты

```sh
docker compose run --rm --build tests
```

Compose собирает образ с PHP 8.4.27, устанавливает зависимости из `composer.lock` и ждёт готовности PostgreSQL 18 и Redis 8. Затем запускается PHPUnit. Команду можно повторять после изменения кода.

Файл `.env`, локальные PHP и Composer, токен банка и отдельный воркер не нужны. Тесты подменяют ответы банка, используют отдельную базу `payments_test` и проверяют доставку заданий через Redis. Порты сервисов на хосте не открываются.

Успешный запуск завершается строкой `OK` и кодом 0. Пропущенные тесты и пустая выборка считаются ошибкой.

## Отдельные тесты

Набор `Unit` работает без PostgreSQL и Redis.

```sh
docker compose run --rm --build --no-deps tests --testsuite Unit
```

После сборки можно отдельно запустить набор `Feature` или выбрать тесты по имени класса или метода.

```sh
docker compose run --rm tests --testsuite Feature
docker compose run --rm tests --filter PaymentApiTest
docker compose run --rm tests --filter test_redis_redelivery_cannot_submit_a_second_transfer
```

## Остановка и очистка

Контейнер с тестами удаляется автоматически. PostgreSQL и Redis продолжают работать до остановки. Данные хранятся в памяти и удаляются при остановке контейнеров.

```sh
docker compose down
```
