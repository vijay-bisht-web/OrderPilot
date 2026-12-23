<?php

/** PIM routes are registered through the existing authenticated page wrapper. */
final class PimController
{
    private function catalogueService(): PimCatalogue
    {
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
        $this->page('dashboard', ['counts' => $catalogue->summary(), 'recent' => $catalogue->products('', '', 5, 1)['rows']]);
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
        $this->page('product', ['product' => $product]);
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
        $this->page('assets');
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
        $this->page('settings');
    }

    public function export(): void
    {
        csvDownload('pim-catalogue-' . date('Y-m-d') . '.csv', [
            'Product ID', 'Name', 'Handle', 'Description', 'SEO title', 'SEO description',
            'Active', 'Shopify product ID', 'SKU', 'Size', 'Colour', 'Price',
        ], $this->catalogueService()->exportRows());
    }
}
