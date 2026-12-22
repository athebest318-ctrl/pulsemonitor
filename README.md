# PulseMonitor — система мониторинга производительности высоконагруженных приложений

Учебный проект для Docker Compose, сохраняющий дизайн браузерного прототипа. Два режима: виртуальные приложения с математической моделью и реальные доступные HTTP-приложения. В отличие от опубликованной браузерной демоверсии, это самостоятельный backend/frontend-проект.

## 1. Запуск (Windows 11 / WSL2 / Docker Desktop)

Распакуйте архив, откройте терминал в папке pulsemonitor-full. Запустите Docker Desktop.

PowerShell:
```powershell
Copy-Item .env.example .env
docker compose config
docker compose up -d --build
docker compose ps
```

WSL:
```bash
cp .env.example .env
docker compose config
docker compose up -d --build
docker compose ps
```

Первый запуск скачивает официальные образы и устанавливает Composer/npm-зависимости; нужен интернет. После состояния healthy откройте http://localhost:8088.

| Сервис | Адрес |
|---|---|
| PulseMonitor (React + Laravel REST) | http://localhost:8088 |
| Grafana | http://localhost:3000 |
| RabbitMQ Management | http://localhost:15672 |
| Реальный Demo API | http://localhost:8089/api/products |
| OpenAPI Demo | http://localhost:8089/openapi.json |
| Метрики Demo API | http://localhost:8089/metrics |

Grafana: admin / pulse_dev_password. RabbitMQ: pulse / pulse_dev_password. Это учебные локальные учетные данные. Измените пароли в .env при необходимости до первого запуска. Порты привязаны к 127.0.0.1; не публикуйте этот стенд в Интернет без реализации аутентификации, TLS и ограничения доступа.

Если порт занят, измените PULSE_PORT, GRAFANA_PORT или RABBITMQ_PORT. Ссылки в настройках React рассчитаны на значения по умолчанию.

## 2. Технологии и реализация

| Технология | Реализация |
|---|---|
| Laravel 12 | Контроллер REST API, валидация, миграции, Artisan collector/worker |
| PostgreSQL 16 | 6 сущностей, индексы по приложению и времени, транзакции создания приложения, регистрации теста и инцидентов |
| Redis 7 | Кэш API, предыдущие значения счётчиков для расчёта rate, Pub/Sub |
| RabbitMQ | Долговечная очередь pulse.load_tests с подтверждением публикации и обработки; отдельный worker |
| Docker Compose | 11 сервисов |
| React | Dashboard, приложения, тесты, инциденты, журнал, настройки; фильтрация, графики, CSV |
| WebSocket | Node.js gateway: Redis Pub/Sub → WebSocket → React; резервный HTTP-опрос |
| k6 | Реальная нагрузка, 3 профиля, виртуальные пользователи, длительность, результаты JSON; worker запускает k6 |
| Grafana + Prometheus | Автоматическое подключение Prometheus, подготовленный dashboard |
| Demo API | Реальный HTTP-сервис Node.js: товары, заказы, OpenAPI, health, с измеряемыми счётчиками и histogram |

## 3. Демонстрация на защите

1. Откройте PulseMonitor. Mini-Shop, Tazalyk System и Cloud API — виртуальные приложения. Demo API (реальный) — настоящий сервис внутри Docker.
2. В разделе «Приложения» выберите Mini-Shop → «Сбои API». Проверьте инцидент, переключитесь обратно — инцидент устраняется автоматически.
3. В «Нагрузочных тестах» выберите Mini-Shop, GET /api/products, 100 VU, 30 сек. Это симуляция.
4. Выберите Demo API (реальный). Нажмите «Импорт API» в разделе «Приложения», если хотите обновить операции из OpenAPI.
5. Выберите GET /api/products, 10–30 VU, 30 сек., отметьте разрешение на тестирование. В этом случае запускается k6, который посылает реальные HTTP-запросы. 
6. Смотрите RPS, p95, долю ошибок в PulseMonitor и в Grafana (папка PulseMonitor / PulseMonitor · Monitor). История тестов и инциденты остаются в PostgreSQL.
7. Экспортируйте CSV с датами в локальном часовом поясе.

## 4. Подключение собственного Mini-Shop / FastAPI

В своем проекте добавьте prometheus-fastapi-instrumentator в requirements и импорт в main.py после создания app:

```python
from prometheus_fastapi_instrumentator import Instrumentator
Instrumentator().instrument(app).expose(app)
```

Предусмотрите GET /health, возвращающий 200 при доступном сервисе. FastAPI обычно предоставляет /openapi.json; если путь другой — укажите его в форме.

Если Mini-Shop запущен на Windows/WSL на порту 8000, сделайте порт доступным с Docker-хоста (например, опубликуйте его в compose, а uvicorn запустите на 0.0.0.0). Добавьте приложение в режиме «Реальное приложение» с адресом http://host.docker.internal:8000, /openapi.json, /metrics, /health. Для двух отдельных Compose-проектов можно использовать общую Docker-сеть и имя сервиса, если оно разрешено в MONITOR_ALLOWED_HOSTS.

В форме отметьте «Импортировать операции из OpenAPI» либо внесите список вручную (одна строка = METHOD /path). В тестах HTTP-метод выбирается только из операций указанного эндпоинта. Для маршрута /api/products/{id} подставьте конкретный /api/products/1.

Для внешнего собственного тестового сервера добавьте его hostname в MONITOR_ALLOWED_HOSTS в .env и пересоздайте backend, collector, worker. Проверьте сетевую доступность и разрешение на тестирование. Redirects отключены. По умолчанию реальные POST/PUT/PATCH/DELETE запрещены; включайте MONITOR_ALLOW_MUTATING_TESTS=true только на тестовой БД и осознавая возможное изменение данных. Для метода можно указать JSON body. Рабочий стенд не проксирует произвольные публичные URL — хосты должны быть в allowlist.

## 5. Сбор реальных метрик

- Health запрос проверяет доступность и измеряет probe_ms. Он не заменяет измерение p95.
- /metrics считывается с интервалом COLLECT_INTERVAL, вычисляются дельты http_requests_total, доля 4xx/5xx и p95 по гистограмме http_request_duration_seconds_bucket (также поддержаны базовые имена Spring http_server_requests_seconds_*). Значения p95 приближенные по bucket.
- Отсутствующие метрики остаются NULL («—»), а не выдумываются. CPU/RAM/диск принимаются из нормированных gauges pulse_cpu_percent, pulse_ram_percent, pulse_disk_percent, если их предоставляет приложение. Для системных метрик других проектов потребуется соответствующий экспортер или инструментирование. Demo API измеряет CPU процесса и RAM относительно лимита контейнера (при доступном cgroup v2).
- В симуляции модель задается обычным RPS и условной емкостью. Реальная пропускная способность определяется тестированием и не вводится вручную.
- Кэширование dashboard и дельт счетчиков — в Redis. WebSocket доставляет уведомления об обновлениях, после них React вызывает REST API.
- Снимки PostgreSQL автоматически очищаются по METRIC_RETENTION_HOURS (24 ч по умолчанию). Prometheus хранит собственную историю 7 дней. Поля отображаются как среднее по сервисам; суммарный RPS — сумма, общий P95 — максимум по сервисам.

## 6. Структура базы данных

applications → endpoints (1:N), metric_samples (1:N), load_tests (1:N), incidents (1:N), events (1:N, optional).
Основные индексы: metric_samples(application_id, sampled_at), metric_samples(sampled_at), load_tests(application_id,status), incidents(application_id,status), events(created_at), уникальный endpoints(application_id,path,method). Блокировка строки приложения и транзакция не допускают одновременно два активных теста для одного приложения.

## 7. Проверки и диагностика

```bash
docker compose ps
docker compose logs --tail=100 backend collector worker gateway
docker compose exec backend php artisan route:list
docker compose exec backend php artisan migrate:status
docker compose exec worker k6 version
docker compose exec postgres psql -U pulse -d pulsemonitor -c "\\dt"
python scripts/smoke.py
```

Smoke-тест проводит разрешенный 15-секундный тест собственного Demo API и проверяет OpenAPI, результат k6, метрики, Grafana. Запускайте после готовности сервиса; если уже выполняется тест Demo API — дождитесь завершения. Для остановки контейнеров: docker compose down. Не добавляйте -v, если надо сохранить данные.
 
## 8. Ограничения и состояние проверки

Локальный учебный стенд, не production: REST API без пользовательской авторизации, отсутствуют централизованный сбор логов со сторонних приложений, TLS и аутентификация к защищённым метрикам, полноценные distributed traces. Реальный режим измеряет только реально доступные метрики, никаких имитированных показателей для real не подставляется.

Код подготовлен как Docker-проект. В среде создания отсутствуют Docker, PHP и Composer; поэтому полный сбор и запуск контейнеров не были выполнены здесь. Проверен реальный Demo API (HTTP-запросы/метрики), структура YAML/JSON и синтаксис Node-сервисов. После первого запуска примените smoke-тест. При ошибке сборки или запуска приложите вывод docker compose logs.
