<?php

class CustomerController
{
    public function index(string $error = ''): void
    {
        $search = trim($_GET['search'] ?? '');
        $like   = '%' . $search . '%';

        $db    = getConnection();
        $count = $db->prepare('SELECT COUNT(*) FROM customers WHERE name LIKE ? OR phone LIKE ?');
        $count->execute([$like, $like]);
        $per = perPage();
        [$page, $offset, $pages] = paginate((int) $count->fetchColumn(), $per);

        $statement = $db->prepare(
            'SELECT * FROM customers
             WHERE name LIKE ? OR phone LIKE ?
             ORDER BY id DESC LIMIT ' . $per . ' OFFSET ' . $offset
        );
        $statement->execute([$like, $like]);
        $customers = $statement->fetchAll();

        ob_start();
        require __DIR__ . '/../Views/customers.php';
        $content = ob_get_clean();

        require __DIR__ . '/../Views/layouts/main.php';
    }

    public function store(): void
    {
        checkCsrf();

        $data = [];
        foreach (['name', 'phone', 'email', 'address', 'city', 'state', 'pincode'] as $field) {
            $data[$field] = trim($_POST[$field] ?? '');
        }

        if ($data['name'] === '' || $data['phone'] === '') {
            $this->index('Name and phone are required.');
            return;
        }

        getConnection()->prepare(
            'INSERT INTO customers (name, phone, email, address, city, state, pincode)
             VALUES (:name, :phone, :email, :address, :city, :state, :pincode)'
        )->execute($data);
        logActivity('customer_created', 'customer', (int) getConnection()->lastInsertId());

        header('Location: /customers');
        exit;
    }

    /** Downloads all customers as CSV, with how many orders each has placed. */
    public function export(): void
    {
        logActivity('export', 'customers');
        $rows = getConnection()->query(
            'SELECT c.name, c.phone, c.email, c.address, c.city, c.state, c.pincode, c.created_at,
                (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id) AS orders
             FROM customers c
             ORDER BY c.id'
        )->fetchAll(PDO::FETCH_NUM);

        csvDownload('customers-' . date('Y-m-d') . '.csv', [
            'Name', 'Phone', 'Email', 'Address', 'City', 'State', 'Pincode', 'Created', 'Orders',
        ], $rows);
    }

    /**
     * Looks up city and state for a pincode. The browser asks OUR server (not a third party directly),
     * so the security policy can stay strict and the lookups can be limited.
     */
    public function pincode(): void
    {
        header('Content-Type: application/json');
        $pin = (string) ($_GET['pin'] ?? '');

        if (!preg_match('/^[1-9][0-9]{5}$/', $pin)) {
            echo json_encode(['ok' => false]);
            return;
        }

        if (!RateLimit::hit('pincode:' . ($_SESSION['admin_id'] ?? 0), 60, 60)) {
            http_response_code(429);
            echo json_encode(['ok' => false]);
            return;
        }

        $response  = HttpClient::request('GET', 'https://api.postalpincode.in/pincode/' . $pin, [
            'provider' => 'pincode', 'timeout' => 6, 'retries' => 0,
        ]);

        $office = $response['json'][0]['PostOffice'][0] ?? null;

        if (!$office) {
            echo json_encode(['ok' => false]);
            return;
        }

        echo json_encode(['ok' => true, 'city' => (string) $office['District'], 'state' => (string) $office['State']]);
    }
}
