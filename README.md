# BotHost — Telegram Bot Hosting + Website Hosting + KeyGate

एक ही Railway service में तीन चीज़ें:

| हिस्सा | क्या करता है |
|---|---|
| **KeyGate** | साइट खोलने से पहले Access Key माँगता है। **🔑 Get Key** और **💎 Buy Key** बटन हमेशा दिखते हैं। Plans, Orders, Devices, Reports। |
| **Login / Register** | Key Gate के बाद यूज़र अकाउंट। Admin अकाउंट `ADMIN_USERNAME` से बनता है। |
| **Telegram Bot Hosting** | `.py` / `.zip` डालो → Deploy → Logs, Errors, Deployments इतिहास, Variables, Networking, Settings (Token, Admin ID, Entry बदल सकते हो)। |
| **Website Hosting** | ZIP / HTML फाइल या सीधा कोड → लाइव URL `/s/{नाम}/`। |
| **Admin Links** | Admin Dashboard या Panel से Links जोड़े/हटाए; सभी लॉगिन यूज़र्स को दिखते हैं। |

## Railway Variables

| Variable | ज़रूरी? | उदाहरण | काम |
|---|---|---|---|
| `ADMIN_USERNAME` | हाँ | `admin` | Admin अकाउंट (पहली बार बनता है) |
| `ADMIN_PASSWORD` | हाँ | `StrongPass#123` | Admin अकाउंट + Admin Panel का पासवर्ड |
| `ADMIN_EMAIL` | नहीं | `you@mail.com` | Admin अकाउंट का email |
| `TG_ADMIN_ID` | नहीं | `123456789` | KeyGate बॉट का मालिक (Telegram ID) |
| `BOT_TOKEN` | नहीं | `123:AA...` | KeyGate बॉट का Token (Panel → Settings से भी डाल सकते हो) |
| `BOTDECK_MAX` | नहीं | `3` | गैर-Admin यूज़र अधिकतम कितने Bots बना सकता है |
| `SITES_MAX` | नहीं | `5` | गैर-Admin यूज़र अधिकतम कितनी साइटें |
| `SITE_TITLE` | नहीं | `BotHost` | Header/Title का नाम |

**Volume:** Railway में Volume जोड़ें, **Mount path = `/data`** (database, bot कोड, साइटें इसी में रहती हैं)।

## Deploy

1. इस folder को GitHub पर push करें (या Railway CLI से deploy करें)।
2. Railway → New Project → Deploy from repo.
3. Variables भरें, Volume `/data` जोड़ें।
4. Deploy होने पर Domain खोलें → Key Gate → Panel → Settings से KeyGate Bot का Token डालकर सेव करें (Webhook अपने-आप लग जाएगा)।

## Telegram Bot कैसे होस्ट करें

- **Website से:** Login → 🤖 Bots → Bot Token + Admin ID डालें → फाइल अपलोड करें या Starter Bot लें → ▶ Start।
- **Admin Panel से:** Panel → 🤖 Bots → फाइल के साथ नया Bot।
- **KeyGate बॉट से (सिर्फ़ Admin):** Bot की `.py`/`.zip` फाइल भेजें, Caption में लिखें:
  `/host BOT_TOKEN ADMIN_ID नाम` — फिर `/botstart ID`, `/botlogs ID`, `/bots`।

Bot Python 3 में चलता है और long polling से जुड़ता है (कोई domain/port नहीं चाहिए)।
`requirements.txt` Deployments टैब में लिखें, या ZIP के अंदर रखें।

## सुरक्षा

- हर Bot अलग Linux UID में चलता है। वह दूसरे Bots, database या config नहीं पढ़ सकता।
- Bot के Token logs में `••••TOKEN••••` बनकर छुप जाता है।
- Hosted साइटों में PHP या कोई script execute नहीं होती। HTML/SVG `sandbox` में चलते हैं।
- Login/Key/Admin पर rate limit है। सभी forms CSRF से सुरक्षित हैं।
- Telegram से भेजा Token वाला message हटाने की कोशिश होती है।

## फाइलें

```
Dockerfile · start.sh · supervisor.py   (Server + Bot supervisor)
web/
  config.php      DB, session, CSRF, helpers, site MIME whitelist
  ui.php          सभी पेजों का layout और CSS
  keygate.php     Key सिस्टम, Telegram बॉट लॉजिक, Admin कमांड
  lib_bot.php     Bot hosting core (create, deploy, env, status)
  gate.php        Key Gate (Get Key / Buy Key)
  shop.php        Buy Key: प्लान, UTR, Order status
  hook.php        Telegram webhook
  login.php · register.php · logout.php · index.php
  dashboard.php   Bots, Websites, Links (Admin भी यहीं से Links मैनेज करता है)
  botdeck.php     Bot Hosting UI + live JSON API
  websites.php    Website Hosting UI
  view_site.php   होस्ट की गई साइट सर्व करना (सिर्फ़ static)
  panel.php       Admin Panel
  .htaccess       /s/{slug}/ routing
```
