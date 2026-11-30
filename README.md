# Telegram Lotto Mini App

A private Telegram Mini App built with Symfony 7.4 LTS, Twig and PHP 8.2+.
It adapts the six-of-49 simulator from [java-lotto-simulator](https://github.com/Roman-Gal/java-lotto-simulator).

Choose six numbers, simulate independent draws until an exact match, and keep the results in your personal history.
Access to the API is restricted to one configured Telegram account, after server-side verification of Telegram's signed launch data.

Deployment target: an isolated PHP website on myDevil, with only `public/` exposed to the web.

Never commit `.env.local`, database files or bot tokens.
