<?php
/* Logout: सिर्फ़ site login खत्म होता है; Key Gate का session और Admin cookie वैसे ही रहते हैं */
require_once __DIR__ . '/keygate.php';
logout_user();
flash('आप लॉगआउट हो गए');
redirect('login.php');
