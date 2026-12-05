# NoCustPay for WiseCP

## Description

Accept crypto payments (USDT, USDC, ETH, BTC) in WiseCP through NoCustPay. Customers see a pay button with the amount due on the invoice, pay on the NoCustPay checkout, and the invoice is marked paid once NoCustPay confirms the payment. You can change the pay button text and test everything in sandbox mode first.

## Requirements

- WiseCP V5
- PHP 8.2 or newer with `curl` and `json`
- MySQL or MariaDB
- A NoCustPay account with an API key (`payments:read` and `payments:write`) and a webhook signing secret

## Installation

1. Download `wisecp-<version>.zip` from the [latest release](https://github.com/nocustpay/nocustpay-wisecp/releases/latest). It is ready to install, with nothing to build; the "Source code" archives are not.
2. Extract it in your WiseCP root folder, so its `coremio/` folder merges with WiseCP's.
3. In the WiseCP admin, open **Settings > Payment Methods** and enable **NoCustPay Crypto**.
4. Paste your API key and webhook signing secret from the NoCustPay dashboard, set the pay button text if you want, and save.
