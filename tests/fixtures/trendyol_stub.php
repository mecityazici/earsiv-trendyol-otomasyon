<?php
/**
 * Test fixture: sahte Trendyol API sunucusu.
 * AutomationFlowTest, uploadTrendyolSellerInvoiceFile'ın gerçek HTTP POST'unu
 * karşılamak için `php -S` ile bunu ayağa kaldırır. Her isteğe 200 + JSON döner.
 */
header('Content-Type: application/json');
echo json_encode(['ok' => true, 'stub' => true, 'uri' => $_SERVER['REQUEST_URI'] ?? '']);
