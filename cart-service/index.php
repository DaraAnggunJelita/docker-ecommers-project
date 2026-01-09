<?php
require 'vendor/autoload.php';

$router = new \Bramus\Router\Router();

// Koneksi Redis (cart-db adalah nama service di docker-compose)
$redis = new Predis\Client([
    'scheme' => 'tcp',
    'host'   => 'cart-db', 
    'port'   => 6379,
]);

// Helper untuk kirim JSON
function responseJson($data, $status = 200) {
    header('Content-Type: application/json');
    http_response_code($status);
    echo json_encode($data);
    exit;
}

// 1. Route Test
$router->get('/test', function() {
    responseJson(['message' => 'Cart Service Simple is Running']);
});
$router->post('/carts', function() use ($redis) {
    $body = json_decode(file_get_contents('php://input'), true);

    $userId    = $body['user_id'] ?? null;
    $productId = $body['product_id'] ?? null;
    $qty       = (int) ($body['quantity'] ?? 1);

    if (!$userId || !$productId || $qty <= 0) {
        responseJson(['message' => 'Data tidak valid'], 400);
    }

    $cartKey = "cart:$userId";
    $newQty = $redis->hincrby($cartKey, $productId, $qty);

    responseJson([
        'message' => 'Cart berhasil diperbarui',
        'product_id' => $productId,
        'quantity' => $newQty
    ]);
});

$router->put('/carts', function() use ($redis) {
    $body = json_decode(file_get_contents('php://input'), true);

    $userId    = $body['user_id'] ?? null;
    $productId = $body['product_id'] ?? null;
    $qty       = $body['quantity'] ?? null;

    if (!$userId || !$productId || $qty === null) {
        responseJson(['message' => 'Data tidak lengkap'], 400);
    }

    $qty = (int) $qty;
    $cartKey = "cart:$userId";

    if (!$redis->hexists($cartKey, $productId)) {
        responseJson(['message' => 'Produk tidak ada di cart'], 404);
    }

    if ($qty <= 0) {
        $redis->hdel($cartKey, $productId);
        responseJson(['message' => 'Produk dihapus dari cart']);
    }

    $redis->hset($cartKey, $productId, $qty);

    responseJson([
        'message' => 'Quantity berhasil diubah',
        'product_id' => $productId,
        'quantity' => $qty
    ]);
});


// 3. Get Cart (GET) - Pakai user_id di URL
$router->get('/carts/(\d+)', function($userId) use ($redis) {
    $cartData = $redis->hgetall("cart:$userId");
    $items = [];
    $total = 0;
    $client = new \GuzzleHttp\Client();

    foreach ($cartData as $productId => $qty) {
        try {
            // Manggil Product Service (Node.js) internal Docker
            $res = $client->request('GET', "http://product-services:3000/products/$productId");
            $product = json_decode($res->getBody(), true)['data'];
            
            $items[] = [
                'name' => $product['name'],
                'product_id' => $productId,
                'price' => $product['price'],
                'quantity' => (int)$qty,
                'subtotal' => $product['price'] * $qty
            ];
            $total += ($product['price'] * $qty);
        } catch (\Exception $e) {
            continue; // Lewati jika produk tidak ketemu
        }
    }

    responseJson(['user_id' => $userId, 'items' => $items, 'total' => $total]);
});
// 4. Get All Carts (Melihat semua keranjang dari semua user)
$router->get('/carts/all', function() use ($redis) {
    // A. Ambil semua kunci yang diawali dengan "cart:"
    $keys = $redis->keys('cart:*');
    $allCarts = [];
    $client = new \GuzzleHttp\Client();

    foreach ($keys as $key) {
        // Ambil user_id dari nama key (misal "cart:10" jadi "10")
        $userId = str_replace('cart:', '', $key);
        $cartData = $redis->hgetall($key);
        
        $items = [];
        $userTotal = 0;

        foreach ($cartData as $productId => $qty) {
            try {
                // Ambil info produk dari Product Service
                $res = $client->request('GET', "http://product-services:3000/products/$productId");
                $product = json_decode($res->getBody(), true)['data'];
                
                $price = $product['price'];
                $items[] = [
                    'product_id' => $productId,
                    'name' => $product['name'],
                    'price' => $price,
                    'quantity' => (int)$qty,
                    'subtotal' => $price * $qty
                ];
                $userTotal += ($price * $qty);
            } catch (\Exception $e) {
                continue; 
            }
        }

        // Masukkan ke array utama
        $allCarts[] = [
            'user_id' => $userId,
            'items' => $items,
            'total_belanja' => $userTotal
        ];
    }

    responseJson([
        'total_users_active' => count($allCarts),
        'all_user_carts' => $allCarts
    ]);
});
$router->delete('/carts/(\d+)', function($userId) use ($redis) {
    $redis->del("cart:$userId");
    responseJson(['message' => 'Cart berhasil dikosongkan']);
});

// DELETE item tertentu di cart
$router->delete('/carts/(\d+)/(\d+)', function($userId, $productId) use ($redis) {
    $cartKey = "cart:$userId";

    if (!$redis->hexists($cartKey, $productId)) {
        responseJson(['message' => 'Produk tidak ada di cart'], 404);
    }

    $redis->hdel($cartKey, $productId);

    responseJson([
        'message' => 'Produk berhasil dihapus dari cart',
        'product_id' => $productId
    ]);
});



$router->run();