<?php

class CustomerController
{
    public function index(string $error = ''): void
    {
        $search = trim($_GET['search'] ?? '');
        $like   = '%' . $search . '%';

        $statement = getConnection()->prepare(
            'SELECT * FROM customers
             WHERE name LIKE ? OR phone LIKE ?
             ORDER BY id DESC LIMIT 50'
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

        header('Location: /customers');
        exit;
    }
}