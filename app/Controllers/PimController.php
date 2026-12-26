<?php

/** PIM routes are registered through the existing authenticated page wrapper. */
final class PimController
{
    private function catalogueService(): PimCatalogue
    {
        Marketplace::ensureSchema(getConnection());
        return new PimCatalogue(getConnection());
    }

    private function page(string $section, array $data = []): void
    {
        view('pim/workspace', ['section' => $section] + $data);
    }

    private function query(): string
    {
        return is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
    }

    private function pageNumber(): int
    {
        return is_scalar($_GET['page'] ?? 1) ? max(1, (int) ($_GET['page'] ?? 1)) : 1;
    }

    public function dashboard(): void
    {
        $catalogue = $this->catalogueService();
        $db = getConnection();
        $markets = [];
        foreach (Marketplace::CHANNELS as $channel => $unused) {
            foreach (Marketplace::COMPANIES as $company => $name) {
                $markets[$channel][$company] = [
                    'connected' => Marketplace::connection($channel, $company) !== null,
                    'listed' => Marketplace::counts($db, $channel, $company)['listed'],
                ];
            }
        }
        $this->page('dashboard', ['counts' => $catalogue->summary(), 'recent' => $catalogue->products('', '', 5, 1)['rows'], 'markets' => $markets]);
    }

    public function catalogue(): void
    {
        $q = $this->query();
        $filter = is_string($_GET['filter'] ?? null) ? $_GET['filter'] : '';
        $filter = array_key_exists($filter, PimCatalogue::FILTERS) ? $filter : '';
        $this->page('catalogue', ['q' => $q, 'filter' => $filter] + $this->catalogueService()->products($q, $filter, 25, $this->pageNumber()));
    }

    public function product(): void
    {
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $product = $id ? $this->catalogueService()->product($id) : null;
        if (!$product) {
            errorPage(404, 'Product not found', 'Return to the PIM catalogue and select a product.');
        }
        $this->page('product', ['product' => $product, 'images' => PimImages::forProduct(getConnection(), $id)]);
    }

    public function variants(): void
    {
        $q = $this->query();
        $productId = filter_var($_GET['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $this->page('variants', ['q' => $q, 'productId' => $productId] + $this->catalogueService()->variants($q, $productId, 25, $this->pageNumber()));
    }

    public function attributes(): void
    {
        $this->page('attributes', ['groups' => $this->catalogueService()->attributes()]);
    }

    public function assets(): void
    {
        $this->page('assets', ['r2' => Integrations::active('r2') !== null]);
    }

    public function flipkart(): void
    {
        $this->marketplace('flipkart');
    }

    public function amazon(): void
    {
        $this->marketplace('amazon');
    }

    private function company(mixed $value): string
    {
        return is_string($value) && isset(Marketplace::COMPANIES[$value]) ? $value : (string) array_key_first(Marketplace::COMPANIES);
    }

    /** One marketplace, with the three companies as toggle buttons at the top. */
    private function marketplace(string $channel): void
    {
        $db = getConnection();
        Marketplace::ensureSchema($db);
        $company = $this->company($_GET['company'] ?? null);
        $status = is_string($_GET['status'] ?? null) && isset(Marketplace::STATUSES[$_GET['status']]) ? $_GET['status'] : '';
        $q = $this->query();

        $this->page('marketplace', [
            'channel' => $channel, 'company' => $company, 'status' => $status, 'q' => $q,
            'connection' => Marketplace::connection($channel, $company),
            'counts' => Marketplace::counts($db, $channel, $company),
        ] + Marketplace::variants($db, $channel, $company, $q, $status, $this->pageNumber()));
    }

    public function checkListings(): void
    {
        $channel = is_string($_POST['channel'] ?? null) && isset(Marketplace::CHANNELS[$_POST['channel']]) ? $_POST['channel'] : 'flipkart';
        $company = $this->company($_POST['company'] ?? null);
        $db = getConnection();
        Marketplace::ensureSchema($db);
        @set_time_limit(180);

        try {
            $result = Marketplace::check($db, $channel, $company);
            $message = sprintf('%s (%s): checked %d SKU(s), %d listed.', Marketplace::CHANNELS[$channel], Marketplace::COMPANIES[$company], $result['checked'], $result['listed']);
            if ($result['remaining']) {
                $message .= ' ' . $result['remaining'] . ' not checked yet: press "Check listings" again.';
            }
            logActivity('marketplace_check', 'product', null, $message);
            flash('success', $message);
        } catch (Throwable $exception) {
            flash('danger', $exception->getMessage());
        }

        redirect('/pim/' . $channel . '?company=' . urlencode($company));
    }

    /** Reads products from the one Shopify store into the shared catalogue (same safe rules as the Inventory page). */
    public function shopifySync(): void
    {
        $back = backTo('/pim');
        $shop = Integrations::active('shopify');

        if (!$shop) {
            flash('danger', 'Shopify is not connected. Add it under OrderPilot > Settings first.');
            redirect($back);
        }

        @set_time_limit(300);

        try {
            $db = getConnection();
            $result = ProductImporter::fromStore($db, (new ShopifyClient($shop['id'], $shop['config']))->fetchProducts(), false);
            logActivity('shopify_products_import', 'product', null, $result['message']);
            flash('success', 'Shopify products: ' . $result['message']);
        } catch (Throwable $exception) {
            flash('danger', 'Could not copy from Shopify: ' . $exception->getMessage());
        }

        redirect($back);
    }

    public function channels(): void
    {
        $catalogue = $this->catalogueService();
        $this->page('channels', ['counts' => $catalogue->summary(), 'connections' => $catalogue->channels()]);
    }

    public function sync(): void
    {
        $this->page('sync', ['rows' => $this->catalogueService()->sync()]);
    }

    public function dataCheck(): void
    {
        $this->page('data-check', ['counts' => $this->catalogueService()->summary()]);
    }

    public function logs(): void
    {
        $this->page('logs', ['rows' => $this->catalogueService()->activity()]);
    }

    public function settings(): void
    {
        $this->page('settings', ['connections' => $this->catalogueService()->channels()]);
    }

    public function export(): void
    {
        csvDownload('pim-catalogue-' . date('Y-m-d') . '.csv', [
            'Product ID', 'Name', 'Handle', 'Description', 'SEO title', 'SEO description',
            'Active', 'Shopify product ID', 'SKU', 'Size', 'Colour', 'Price', 'On Shopify', 'Listed on Flipkart', 'Listed on Amazon',
        ], $this->catalogueService()->exportRows());
    }
}
