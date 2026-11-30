# Деплой пожеланий и рейтинга

На странице появилась панель слева: форма пожелания с выбором открытки,
лента пожеланий и рейтинг. Работает через `api.php` (PHP + SQLite, один файл).
Каталог `assets/` не менялся.

---

## Шаг 1. На Mac: отправить файлы в GitHub

```bash
cd ~/redcross-advent
cp ~/Downloads/index.html ~/Downloads/api.php .
git add index.html api.php
git commit -m "Пожелания коллег и рейтинг"
git push origin main
```

Если репозиторий ещё не клонирован:

```bash
git clone https://github.com/punkeroff/redcross-advent.git
cd redcross-advent
# скопировать index.html и api.php в эту папку
git add index.html api.php && git commit -m "Пожелания коллег и рейтинг" && git push origin main
```

---

## Шаг 2. На сервере: поставить PHP

```bash
sudo apt update
sudo apt install -y php-fpm php-sqlite3 php-mbstring
php -v
ls /run/php/
```

Последняя команда покажет сокет, например `php8.3-fpm.sock`.
Он понадобится в шаге 4.

---

## Шаг 3. На сервере: забрать файлы

```bash
cd /var/www/ny.redcross.ru
git pull origin main
ls -la index.html api.php
```

---

## Шаг 4. На сервере: включить PHP в nginx

Откройте конфиг сайта:

```bash
sudo nano /etc/nginx/sites-enabled/ny.redcross.ru
```

Внутри блока `server { ... }` (там, где `server_name ny.redcross.ru`),
перед закрывающей скобкой добавьте:

```nginx
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;   # ← ваш сокет из шага 2
    }

    location ~ /\. {
        deny all;
    }
```

Первая секция включает обработку PHP, вторая закрывает доступ к `.git`
и прочим скрытым файлам.

Проверить и перезагрузить:

```bash
sudo nginx -t
sudo systemctl reload nginx
```

Если `nginx -t` ругается — сокет указан неверно, сверьтесь с `ls /run/php/`.

---

## Шаг 5. На сервере: папка для базы

```bash
sudo mkdir -p /var/www/_data
sudo chown www-data:www-data /var/www/_data
sudo chmod 770 /var/www/_data
```

База появится сама: `/var/www/_data/wishes.sqlite`.
Каталог лежит выше папки сайта, по HTTP недоступен.

Права на файлы сайта, чтобы PHP мог их читать:

```bash
sudo chown -R ubuntu:www-data /var/www/ny.redcross.ru
sudo chmod -R g+rX /var/www/ny.redcross.ru
```

---

## Шаг 6. На сервере: ключ для скрытия пожеланий

Ключ хранится в файле, а не в коде — в репозиторий он не попадёт.

```bash
head -c 24 /dev/urandom | base64 | tr -d '/+=' | sudo tee /var/www/_data/token.txt
sudo chown www-data:www-data /var/www/_data/token.txt
sudo chmod 640 /var/www/_data/token.txt
sudo cat /var/www/_data/token.txt      # запишите себе
```

Пока файла нет, скрытие отключено — это безопасный режим по умолчанию.

---

## Шаг 7. Проверка

```bash
curl -s 'https://ny.redcross.ru/api.php?action=ping'
```

Ожидаемо: `{"ok":true,"cards":[...],"time":...}`

Если вернулся сам текст `<?php` — PHP не выполняется, вернитесь к шагу 4.
Если 500 — почти всегда права на `/var/www/_data`:

```bash
sudo tail -30 /var/log/nginx/error.log
sudo journalctl -u php8.3-fpm -n 30 --no-pager
```

Тест отправки пожелания вручную:

```bash
curl -s -X POST 'https://ny.redcross.ru/api.php?action=wish' \
  -H 'Content-Type: application/json' \
  -d '{"name":"Проверка","surname":"Тестовая","text":"Если вы это видите — всё работает","card":"snow","device":"dev_test_0001"}'
```

Затем откройте страницу: пожелание должно быть первым в ленте.
Не забудьте потом скрыть тестовую запись (шаг 9).

---

## Шаг 8. Обновить страницу у себя

Cmd+Shift+R. Кнопка «Пожелания» в шапке должна показывать число записей.

На десктопе панель стоит слева от ёлки, на телефоне выезжает по кнопке.

---

## Шаг 9. Модерация

Скрыть или вернуть пожелание:

```bash
TOKEN=$(sudo cat /var/www/_data/token.txt)
curl -s -X POST 'https://ny.redcross.ru/api.php?action=hide' \
  -H 'Content-Type: application/json' \
  -d "{\"token\":\"$TOKEN\",\"id\":42,\"hidden\":1}"
```

Посмотреть последние записи:

```bash
sudo sqlite3 /var/www/_data/wishes.sqlite \
  "select id, name, surname, substr(text,1,60), hidden, reports
   from wishes order by id desc limit 20;"
```

Если `sqlite3` не установлен: `sudo apt install -y sqlite3`.

Пожелание автоматически скрывается после 5 жалоб с разных устройств.

---

## Что уже работает само

- имя и фамилия — до 40 символов, текст — до 300, HTML вырезается;
- не больше 3 пожеланий с одного IP в час;
- скрытое поле против ботов;
- идентификатор устройства проверяется по шаблону;
- прогресс не уменьшается и не превышает 31;
- лента — 100 последних пожеланий.

## Резервная копия

База — один файл. Копия делается так:

```bash
sudo sqlite3 /var/www/_data/wishes.sqlite ".backup /tmp/wishes-backup.sqlite"
```

## Если что-то не так

| Симптом | Причина |
|---|---|
| В ленте «Сервер пожеланий недоступен» | PHP не обрабатывается или 500 — смотрите шаг 7 |
| `action=ping` отдаёт текст файла | нет `location ~ \.php$` в nginx |
| 500 при отправке | нет прав на `/var/www/_data` |
| Скрытие отвечает 503 | нет файла `token.txt` |
| Панель пустая, ошибок нет | открыт старый `index.html` из кэша — Cmd+Shift+R |
