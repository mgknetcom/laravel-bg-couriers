# Принос

[English](../en/contributing.md) | **Български**

[Съдържание](README.md)

Добре дошли са въпроси и pull request-и, особено записани отговори от реални тестови профили (без лични
данни), които да заменят ръчно написаните примерни отговори.

## Правила

- Всяка промяна да е малка и покрита с тест на Pest с `Http::fake` и примерни отговори.
- Пуснете `composer lint`, `composer analyse` и `composer test` преди pull request.
- Не качвайте данни за вход и реални клиентски данни. Ползвайте `.env` и `Support\Redactor`.
- Всеки драйвер се пише по официалната документация на API на куриера.
- Ползвайте обикновено тире в текста, никога дългото.
- Обновявайте и двата езика на документацията (`docs/en` и `docs/bg`) и `CHANGELOG.md`.

## Нов драйвер

1. Създайте `src/Drivers/<Name>/<Name>Driver.php`, който наследява `Drivers\AbstractDriver`.
2. Върнете операциите му от `capabilities()`. Операциите, които не презаписвате, хвърлят
   `UnsupportedOperation` по подразбиране.
3. Пращайте всяка заявка през `$this->send(fn () => $this->request()->...)`, за да работят времената
   за изчакване, повторенията и мрежовите грешки като при другите драйвери. Ползвайте
   `throwForTransport()` за 5xx и отказан вход и превърнете формата на грешките на куриера в
   `ValidationFailed` или `AuthenticationFailed`.
4. Пазете големите списъци в кеша с `$this->remember()`. За API с ключ за достъп ползвайте
   `CachesAccessToken`.
5. Добавете метод `create<Name>Driver()` в `BgCouriersManager`, блок в `config/bg-couriers.php`,
   примерни отговори в `tests/Fixtures/<name>` и тест.
6. Добавете страница в `docs/en/couriers` и `docs/bg/couriers` и колона в таблиците на README.
