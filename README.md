# Telegram Lotto Mini App

A Telegram Mini App built with Symfony 7.4 LTS, Twig and PHP 8.2+.
It adapts the six-of-49 simulator from [java-lotto-simulator](https://github.com/Roman-Gal/java-lotto-simulator).

Choose six numbers, simulate independent draws until an exact match, and keep the results in your personal history.
Everyone with a Telegram account can use the app. Telegram's signed launch data is verified on the server, and each user's runs and history are isolated by their verified account ID. An optional allowlist can restrict future deployments.

Deployment target: an isolated PHP website on myDevil, with only `public/` exposed to the web.

Never commit `.env.local`, database files or bot tokens.
