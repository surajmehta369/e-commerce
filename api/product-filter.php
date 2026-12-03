
<?php

error_reporting(E_ALL);
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');

require_once "../connection/dbconnect.php";

try {

    $database = new Database();
    $db = $database->connect();

    // --------------------------------------------------
    // GET FILTER VALUES
    // --------------------------------------------------

    $categoryId = isset($_GET['category_id'])
        ? trim($_GET['category_id'])
        : '';

    $brandId = isset($_GET['brand_id'])
        ? trim($_GET['brand_id'])
        : '';

    $minPrice = isset($_GET['min_price'])
        ? trim($_GET['min_price'])
        : '';

    $maxPrice = isset($_GET['max_price'])
        ? trim($_GET['max_price'])
        : '';

    $minDiscount = isset($_GET['min_discount'])
        ? trim($_GET['min_discount'])
        : '';

    $sort = isset($_GET['sort'])
        ? trim($_GET['sort'])
        : 'relevance';

    $excludeId = isset($_GET['exclude_id'])
        ? trim($_GET['exclude_id'])
        : '';

    $page = isset($_GET['page'])
        ? (int) $_GET['page']
        : 1;

    $limit = isset($_GET['limit'])
        ? (int) $_GET['limit']
        : 12;

    $page = max(1, $page);
    $limit = max(1, min(100, $limit));

    $offset = ($page - 1) * $limit;

    $allowedSorts = [
        'relevance',
        'price_low',
        'price_high',
        'discount',
        'newest',
        'oldest'
    ];

    if (!in_array($sort, $allowedSorts, true)) {
        $sort = 'relevance';
    }


    // --------------------------------------------------
    // GET CURRENT PRODUCT INFORMATION
    // --------------------------------------------------

    $relatedContext = null;

    $referenceBrandId = 0;

    if ($excludeId !== '' && ctype_digit($excludeId)) {

        $referenceSql = "
            SELECT
                p.id,
                p.category_id,
                p.brand_id,
                c.name AS category_name,
                b.name AS brand_name
            FROM products p
            LEFT JOIN categories c
                ON c.id = p.category_id
            LEFT JOIN brands b
                ON b.id = p.brand_id
            WHERE p.id = :product_id
            LIMIT 1
        ";

        $referenceStmt = $db->prepare($referenceSql);

        $referenceStmt->bindValue(
            ':product_id',
            (int) $excludeId,
            PDO::PARAM_INT
        );

        $referenceStmt->execute();

        $referenceProduct = $referenceStmt->fetch(
            PDO::FETCH_ASSOC
        );

        if ($referenceProduct) {

            $referenceBrandId = (int) $referenceProduct['brand_id'];

            $relatedContext = [
                'product_id' => (int) $referenceProduct['id'],
                'category_id' => (int) $referenceProduct['category_id'],
                'category_name' => $referenceProduct['category_name'],
                'brand_id' => (int) $referenceProduct['brand_id'],
                'brand_name' => $referenceProduct['brand_name']
            ];

            // Automatically use the current product's category
            // when the user has not manually selected a category.

            if (
                $categoryId === '' &&
                (int) $referenceProduct['category_id'] > 0
            ) {
                $categoryId = (string) $referenceProduct['category_id'];
            }
        }
    }


    // --------------------------------------------------
    // EFFECTIVE PRODUCT VALUES
    // --------------------------------------------------

    $hasVariantsSql = "
        EXISTS (
            SELECT 1
            FROM product_variants v
            WHERE v.product_id = p.id
              AND v.status = 1
        )
    ";

    $effectivePriceSql = "
        CASE
            WHEN $hasVariantsSql THEN (
                SELECT MIN(v.price)
                FROM product_variants v
                WHERE v.product_id = p.id
                  AND v.status = 1
            )
            ELSE p.price
        END
    ";

    $effectiveOriginalPriceSql = "
        CASE
            WHEN $hasVariantsSql THEN (
                SELECT v.original_price
                FROM product_variants v
                WHERE v.product_id = p.id
                  AND v.status = 1
                ORDER BY v.price ASC, v.id ASC
                LIMIT 1
            )
            ELSE p.original_price
        END
    ";

    $effectiveDiscountSql = "
        CASE
            WHEN ($effectiveOriginalPriceSql) > ($effectivePriceSql)
                 AND ($effectiveOriginalPriceSql) > 0
            THEN ROUND(
                (
                    (
                        ($effectiveOriginalPriceSql)
                        - ($effectivePriceSql)
                    )
                    / ($effectiveOriginalPriceSql)
                ) * 100
            )
            WHEN NOT ($hasVariantsSql)
            THEN COALESCE(p.discount, 0)
            ELSE 0
        END
    ";

    $effectiveStockSql = "
        CASE
            WHEN $hasVariantsSql THEN (
                SELECT COALESCE(SUM(v.stock), 0)
                FROM product_variants v
                WHERE v.product_id = p.id
                  AND v.status = 1
            )
            ELSE p.stock
        END
    ";


    // --------------------------------------------------
    // BUILD FILTER CONDITIONS
    // --------------------------------------------------

    $where = [
        "p.status = 1"
    ];

    $params = [];


    // Category and its direct subcategories

    if ($categoryId !== '' && ctype_digit($categoryId)) {

        $where[] = "
            p.category_id IN (
                SELECT c.id
                FROM categories c
                WHERE c.id = :category_id
                   OR c.parent_id = :parent_category_id
            )
        ";

        $params[':category_id'] = (int) $categoryId;

        $params[':parent_category_id'] = (int) $categoryId;
    }


    // Manual brand filter

    if ($brandId !== '' && ctype_digit($brandId)) {

        $where[] = "p.brand_id = :brand_id";

        $params[':brand_id'] = (int) $brandId;
    }


    // Exclude current product

    if ($excludeId !== '' && ctype_digit($excludeId)) {

        $where[] = "p.id != :exclude_id";

        $params[':exclude_id'] = (int) $excludeId;
    }


    // Minimum price

    if ($minPrice !== '' && is_numeric($minPrice)) {

        $where[] = "($effectivePriceSql) >= :min_price";

        $params[':min_price'] = (float) $minPrice;
    }


    // Maximum price

    if ($maxPrice !== '' && is_numeric($maxPrice)) {

        $where[] = "($effectivePriceSql) <= :max_price";

        $params[':max_price'] = (float) $maxPrice;
    }


    // Minimum discount

    if ($minDiscount !== '' && is_numeric($minDiscount)) {

        $where[] = "($effectiveDiscountSql) >= :min_discount";

        $params[':min_discount'] = (float) $minDiscount;
    }


    $whereSql = implode(" AND ", $where);


    // --------------------------------------------------
    // SORTING
    // --------------------------------------------------

    switch ($sort) {

        case 'price_low':

            $orderBy = "($effectivePriceSql) ASC";

            break;


        case 'price_high':

            $orderBy = "($effectivePriceSql) DESC";

            break;


        case 'discount':

            $orderBy = "($effectiveDiscountSql) DESC";

            break;


        case 'newest':

            $orderBy = "p.created_at DESC";

            break;


        case 'oldest':

            $orderBy = "p.created_at ASC";

            break;


        case 'relevance':
        default:

            // Same brand products first.
            // Other products from the same category follow.

            if ($referenceBrandId > 0) {

                $orderBy = "
                    CASE
                        WHEN p.brand_id = :related_brand_order
                        THEN 0
                        ELSE 1
                    END ASC,
                    p.id DESC
                ";

            } else {

                $orderBy = "p.id DESC";

            }

            break;
    }


    // --------------------------------------------------
    // COUNT PRODUCTS
    // --------------------------------------------------

    $countSql = "
        SELECT COUNT(*)
        FROM products p
        WHERE $whereSql
    ";

    $countStmt = $db->prepare($countSql);

    foreach ($params as $key => $value) {

        $countStmt->bindValue($key, $value);
    }

    $countStmt->execute();

    $totalProducts = (int) $countStmt->fetchColumn();


    // --------------------------------------------------
    // FETCH PRODUCTS
    // --------------------------------------------------

    $sql = "
        SELECT

            p.id,
            p.sku,
            p.title,
            p.slug,
            p.description,

            COALESCE(
                NULLIF(
                    (
                        SELECT vi.image_path
                        FROM product_variants v
                        INNER JOIN product_variant_images vi
                            ON vi.variant_id = v.id
                        WHERE v.product_id = p.id
                          AND v.status = 1
                          AND vi.status = 1
                          AND vi.image_path <> ''
                        ORDER BY
                            v.id ASC,
                            vi.sort_order ASC,
                            vi.id ASC
                        LIMIT 1
                    ),
                    ''
                ),
                p.image
            ) AS image,

            EXISTS (
                SELECT 1
                FROM product_variants v
                WHERE v.product_id = p.id
                  AND v.status = 1
            ) AS has_variants,

            ($effectivePriceSql) AS price,

            ($effectiveOriginalPriceSql) AS original_price,

            ($effectiveDiscountSql) AS discount,

            ($effectiveStockSql) AS stock,

            p.category_id,
            p.brand_id,

            c.name AS category_name,
            b.name AS brand_name,

            p.attributes,
            p.created_at,
            p.updated_at

        FROM products p

        LEFT JOIN categories c
            ON c.id = p.category_id

        LEFT JOIN brands b
            ON b.id = p.brand_id

        WHERE $whereSql

        ORDER BY $orderBy

        LIMIT :limit
        OFFSET :offset
    ";

    $stmt = $db->prepare($sql);

    foreach ($params as $key => $value) {

        $stmt->bindValue($key, $value);
    }

    if (
        $sort === 'relevance' &&
        $referenceBrandId > 0
    ) {

        $stmt->bindValue(
            ':related_brand_order',
            $referenceBrandId,
            PDO::PARAM_INT
        );
    }

    $stmt->bindValue(
        ':limit',
        $limit,
        PDO::PARAM_INT
    );

    $stmt->bindValue(
        ':offset',
        $offset,
        PDO::PARAM_INT
    );

    $stmt->execute();

    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);


    // --------------------------------------------------
    // PAGINATION
    // --------------------------------------------------

    $totalPages = $totalProducts > 0
        ? (int) ceil($totalProducts / $limit)
        : 0;


    // --------------------------------------------------
    // JSON RESPONSE
    // --------------------------------------------------

    echo json_encode([

        'success' => true,

        'related_context' => $relatedContext,

        'filters' => [

            'category_id' => $categoryId,

            'brand_id' => $brandId,

            'exclude_id' => $excludeId,

            'min_price' => $minPrice,

            'max_price' => $maxPrice,

            'min_discount' => $minDiscount,

            'sort' => $sort

        ],

        'pagination' => [

            'page' => $page,

            'limit' => $limit,

            'total_products' => $totalProducts,

            'total_pages' => $totalPages,

            'has_next_page' => $page < $totalPages,

            'has_previous_page' => $page > 1

        ],

        'count' => count($products),

        'products' => $products

    ], JSON_UNESCAPED_UNICODE);


} catch (Throwable $e) {

    error_log(
        'Product filter error: ' . $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([

        'success' => false,

        'message' => 'Product filter failed.'

    ]);

}
