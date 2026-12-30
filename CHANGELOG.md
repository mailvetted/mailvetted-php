# Changelog

## 0.1.1 (2026-12-30)

No deprecation notice on PHP 8.5 (removed `curl_close`, which has had no effect since PHP 8.0).

## 0.1.0 (2026-12-30)

First release: `verify`, `createBatch`, `getBatch`, `listBatches`, `waitForBatch`, `verifyMany`, `account`, `find`,
`createFindBatch`, `getFindBatch`, `verifyWebhook`; typed exceptions; automatic retries on rate limits.
