# Входная приёмка Zero RPG

## Исходная точка

`feat/expedition-analysis-next`, HEAD и merge-base с локальной ссылкой `origin/main` — `4c1b39e`. Отдельных коммитов ветки сверх этой точки нет. На входе 34 изменённых отслеживаемых файла и 17 новых путей в выводе `git status --short` с объединением файлов каталога middleware. Состав проверялся командами `git status --short`, `git diff --stat`, `git diff --check` и `git merge-base HEAD origin/main`. Исходный diff check прошёл.

PHP Herd 8.4 доступен через отдельный запуск с разрешением. Перед `php artisan test --compact` установлен `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `DB_URL` очищен. Кеш конфигурации отсутствовал. Загрузка Laravel отдельным PHP-процессом подтвердила драйвер SQLite и фактическую базу `:memory:`. Исходный прогон завершился с кодом 0, 207 тестов и 1613 проверок.

## Матрица требований

Номера в каждой строке соответствуют доказательствам по порядку. Ссылки на исторический отчёт дают происхождение вывода. Они не подтверждают повторное выполнение ручной проверки.

| Задачи | Доказательства по порядку | Расхождения и ограничения |
|---|---|---|
| 01–05 | 01 Git и новый прогон; 02 CompareExpeditionStrategiesTest; 03 таблица seed в expedition-strategy-analysis; 04 expedition-simulator-audit; 05 ResourceAwareExpeditionReportTest | Исторические численные серии 03 ещё не повторены |
| 06–10 | 06 CompareExpeditionStrategies; 07 RouteUsageReportTest; 08 разбивка по уровням в expedition-strategy-analysis; 09 expedition-balance-proposals; 10 предыдущий отчёт | Повтор контрольного CLI подлежит задаче 138 |
| 11–15 | 11 expedition-simulator-audit; 12 ResourceAwareExpeditionReportTest; 13 ExpeditionResourcePolicyTest; 14 ExpeditionInventoryLedgerTest; 15 LootPrioritySorterTest | Порог нулевой целостности различается между моделью и игрой |
| 16–20 | 16 таблица чистого металла в expedition-strategy-analysis; 17 ResourceAwareExpeditionReportTest; 18 исторические повторные seed; 19 сводка об экономике; 20 предыдущий отчёт | Для 18 использованы сохранённые результаты |
| 21–26 | 21 core-stabilization; 22 GameTransactionsTest (откат журнала старта); 23 повтор продажи в GameTransactionsTest; 24 RobotRepairTest и тесты ёмкости; 25 game-validation Blade; 26 предыдущий отчёт | 23 реальная конкуренция не доказана. 22 тест отказа охватывает одну операцию |
| 27–32 | 27 LocationUnlockTest и ExpeditionController; 28 GameTransactionsTest; 29 ExpeditionEventApplierTest и GameTransactionsTest; 30 CriticalExpeditionTest; 31 DashboardController и Blade; 32 GameTransactionsTest | 27 старт при нулевой целостности разрешён, решение открыто |
| 33–38 | 33 Robot::usedStorage; 34 ExpeditionLootGenerator и тесты маршрутов; 35 ConstructionSecurityTest и RobotRepairSecurityTest; 36–37 GameTransactionsTest; 38 inventory Blade | 38 браузерная интерактивность не подтверждена |
| 39–44 | 39 GameTransactionsTest; 40 BatteryProcessor и ExpeditionProcessor; 41 RobotRepairCostTest; 42 RobotRepairTest; 43 RepairBayInterfaceTest; 44 DashboardController и Blade | 40 конкуренция ожидает отдельной проверки |
| 45–50 | 45 config/buildings.php; 46 BuildingConstructionTest и WarehouseUpgradeTest; 47–48 ConstructionSecurityTest; 49 RobotRepairSecurityTest и WarehouseUpgradeTest; 50 CentralAiOverviewTest | У действующих строек нет таймера |
| 51–56 | 51 ExpeditionProcessor и ExpeditionEventApplier; 52–53 GameTransactionsTest; 54 LocationUnlockTest и RobotEquipmentTest; 55 dashboard Blade; 56 RobotEquipmentTest | 56 тесты не заменяют сквозную приёмку |
| 57–62 | 57–58 core-stabilization; 59 RobotEquipmentTest и GameTransactionsTest; 60 GameTransactionsTest; 61 expedition-strategy-analysis; 62 expedition-balance-proposals | 61 историческая модель со своими допущениями |
| 63–68 | 63 dashboard Blade; 64 navigation Blade; 65 dashboard, inventory и central-ai Blade; 66 предыдущий отчёт; 67 game-validation Blade; 68 app.js и middleware токенов | 66 предыдущий замер разметки, 68 браузерный путь не подтверждён |
| 69–74 | 69 GameTransactionsTest, ConstructionSecurityTest и RobotEquipmentTest; 70 тесты валидации количества; 71 маршруты и гостевой тест; 72 пакетные загрузки в DashboardController и RobotStatsCalculator; 73 тест архива и индекс; 74 предыдущий отчёт | 71 подтверждение почты необязательно. 72 замеры запросов и 74 повторный анализ логов отсутствуют |
| 75–80 | 75–76 GameTransactionsTest и целевые тесты; 77 CompareExpeditionStrategiesTest и исторический запуск; 78 две миграции и историческая репетиция; 79 исходные PHPUnit и diff check; 80 предыдущий отчёт | 78 репетиция ожидается в задаче 133. 79 текущие Pint и Vite ещё не сверены |

## Критические операции и пробелы

- Регистрация, высокая серьёзность для затронутого аккаунта. `resources/views/livewire/pages/auth/register.blade.php` вызывает `User::create`, а `app/Models/User.php` создаёт робота и базу после INSERT пользователя. Исключение при создании базы оставляет аккаунт и робота без базы, из-за чего операции базы обращаются к отсутствующей записи. Сценарий записан в `RegistrationTest`.
- `Robot::transaction` повторно загружает владельца. SQLite не реализует семантику построчной блокировки `lockForUpdate`; фактическая координация зависит от транзакции и конкуренции писателей. Последовательные тесты `GameTransactionsTest` не доказывают поведение при одновременных запросах.
- `PreventDuplicateGameSubmission` фиксирует токен в общей транзакции. Клиенты без токена используют старый контракт. Для сроков хранения токенов и применения подтверждения почты требуется решение владельца.
- Проверены существующие assertions по откату старта, однократной награде, балансу склада и владению. Остаются пробелы в инъекции исключений после частичных списаний и параллельной работе отдельных соединений.

## Решение входного контроля

PASS для перехода к зависимым работам. Тест отказа регистрации до исправления упал при проверке отсутствия записи пользователя (код 1). После атомарного создания аккаунта, робота и базы целевые проверки дали 3 теста и 10 assertions, полный прогон дал 208 тестов и 1618 assertions. Оба кода 0. Pint первоначально обнаружил отступы цепочек в routes/web.php. Повторный Pint --test --dirty и git diff --check прошли с кодом 0. Зафиксированные пробелы в конкурентной и браузерной приёмке сохраняются.
