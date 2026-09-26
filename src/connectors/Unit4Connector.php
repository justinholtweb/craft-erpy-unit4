<?php

namespace justinholtweb\erpyunit4\connectors;

use Craft;
use DateTime;
use DateTimeInterface;
use justinholtweb\erpy\auth\BasicAuth;
use justinholtweb\erpy\auth\OAuth2ClientCredentials;
use justinholtweb\erpy\base\AuthInterface;
use justinholtweb\erpy\base\Capabilities;
use justinholtweb\erpy\base\Connector;
use justinholtweb\erpy\base\Direction;
use justinholtweb\erpy\base\Entity;
use justinholtweb\erpy\base\FetchCriteria;
use justinholtweb\erpy\base\Field;
use justinholtweb\erpy\base\HealthResult;
use justinholtweb\erpy\base\Page;
use justinholtweb\erpy\base\PushResult;
use justinholtweb\erpy\base\Transport;
use justinholtweb\erpy\models\canonical\ErpCredit;
use justinholtweb\erpy\models\canonical\ErpCustomer;
use justinholtweb\erpy\models\canonical\ErpOrder;
use justinholtweb\erpy\models\canonical\ErpOrderStatus;
use justinholtweb\erpy\models\canonical\ErpProduct;
use justinholtweb\erpy\models\canonical\ErpStock;

/**
 * Unit4 ERP (ERPx and Business World).
 *
 * Unit4 is the most customer-shaped ERP in this family. Two Unit4 estates rarely expose the same
 * resources: the API surface depends on which modules are licensed, how the customer's partner
 * configured them, and whether the deployment is ERPx or the older Business World on-premise.
 * There is no single set of endpoint names that would be correct for everybody.
 *
 * So this connector is honest about that rather than guessing. Every resource path is a setting,
 * the defaults are the ERPx conventions, both authentication schemes Unit4 supports are offered,
 * and any field this connector reads can be corrected on Erpy's mapping screen with a rule
 * targeting the canonical field. That is not a shortcut — it is the only design that survives
 * contact with a real Unit4 implementation.
 *
 * The changed-since query parameter is a setting for the same reason (`lastChangedFrom` on ERPx).
 * Capabilities are static, so delta stays declared; blanking the setting makes every delta sync
 * a full read, which is slower but cannot miss a record.
 */
class Unit4Connector extends Connector
{
    public static function handle(): string
    {
        return 'unit4';
    }

    public static function displayName(): string
    {
        return 'Unit4 ERP';
    }

    public static function vendor(): string
    {
        return 'Unit4';
    }

    public static function description(): string
    {
        return 'Unit4 ERPx and Business World. Every resource path is configurable, because no two Unit4 estates expose the same one.';
    }

    public static function setupUrl(): ?string
    {
        return 'https://docs.unit4.com/';
    }

    public static function capabilities(): Capabilities
    {
        return Capabilities::make()
            ->supports(Entity::CUSTOMER, Direction::PULL, delta: true, pageSize: 100)
            ->supports(Entity::PRODUCT, Direction::PULL, delta: true, pageSize: 100)
            ->supports(Entity::INVENTORY, Direction::PULL, delta: false, pageSize: 100)
            ->supports(Entity::ORDER, Direction::PUSH)
            ->supports(Entity::ORDER_STATUS, Direction::PULL, delta: true, pageSize: 100)
            ->supports(Entity::CREDIT, Direction::PULL, pageSize: 100)
            ->withMultiCompany();
    }

    public static function settingsFields(): array
    {
        return [
            Field::url('baseUrl', Craft::t('erpy', 'API base URL'), [
                'required' => true,
                'placeholder' => 'https://example.unit4cloud.com/api',
                'instructions' => Craft::t('erpy', 'Everything up to but not including the resource name.'),
            ]),
            Field::text('company', Craft::t('erpy', 'Company'), [
                'required' => true,
                'instructions' => Craft::t('erpy', 'Sent as the companyId parameter on every request.'),
            ]),

            Field::heading(Craft::t('erpy', 'Authentication')),
            Field::select('authType', Craft::t('erpy', 'Scheme'), [
                'oauth' => Craft::t('erpy', 'OAuth 2.0 client credentials (ERPx cloud)'),
                'basic' => Craft::t('erpy', 'HTTP Basic (Business World on-premise)'),
            ], ['default' => 'oauth']),
            Field::url('tokenUrl', Craft::t('erpy', 'Token endpoint'), [
                'instructions' => Craft::t('erpy', 'Required for OAuth. Your Unit4 Identity Services token URL.'),
            ]),
            Field::text('scope', Craft::t('erpy', 'Scope'), []),
            Field::text('clientId', Craft::t('erpy', 'Client ID / username'), ['required' => true]),
            Field::secret('clientSecret', Craft::t('erpy', 'Client secret / password'), ['required' => true]),

            Field::heading(
                Craft::t('erpy', 'Resources'),
                Craft::t('erpy', 'Unit4 estates differ. These are the ERPx conventions — change any that your deployment names differently, and correct individual field names on the mapping screen.'),
            ),
            Field::text('productsResource', Craft::t('erpy', 'Products'), ['default' => 'v1/products']),
            Field::text('stockResource', Craft::t('erpy', 'Stock'), ['default' => 'v1/inventory/balances']),
            Field::text('customersResource', Craft::t('erpy', 'Customers'), ['default' => 'v1/customers']),
            Field::text('ordersResource', Craft::t('erpy', 'Sales orders'), ['default' => 'v1/salesorders']),
            Field::text('modifiedSinceParam', Craft::t('erpy', 'Changed-since parameter'), [
                'default' => 'lastChangedFrom',
                'instructions' => Craft::t('erpy', 'The query parameter your estate filters on for records changed since a moment, sent with a UTC timestamp on every delta sync. Ask your implementation partner what yours is called. Leave blank if there is none: every sync then reads everything, which is slower but misses nothing.'),
            ]),
            Field::text('probeResource', Craft::t('erpy', 'Resource to test with'), [
                'default' => 'v1/products',
                'instructions' => Craft::t('erpy', 'Used by the Test button. Any resource this user can read.'),
            ]),
        ];
    }

    protected function buildAuth(): ?AuthInterface
    {
        if ((string)$this->setting('authType', 'oauth') === 'basic') {
            return new BasicAuth(usernameField: 'clientId', passwordField: 'clientSecret');
        }

        return new OAuth2ClientCredentials(
            tokenUrl: fn($connection) => (string)$connection->getSetting('tokenUrl'),
            scope: fn($connection) => (string)$connection->getSetting('scope') ?: null,
        );
    }

    protected function buildTransport(): Transport
    {
        return (new Transport())
            ->setBaseUri(rtrim((string)$this->setting('baseUrl'), '/'))
            ->setDefaultHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->setRateLimit(4)
            ->setTimeout(90);
    }

    protected function probe(): HealthResult
    {
        $resource = (string)$this->setting('probeResource', 'v1/products');
        $response = $this->transport()->get($resource, $this->companyQuery(['pageSize' => 1]));

        if (!$response->ok()) {
            return HealthResult::fail($response->errorMessage(), match (true) {
                $response->status === 401 => [
                    (string)$this->setting('authType', 'oauth') === 'oauth'
                        ? Craft::t('erpy', 'Check the token endpoint and scope as well as the client id and secret — Unit4 Identity Services rejects an unknown scope the same way it rejects a bad secret.')
                        : Craft::t('erpy', 'Check the username and password, and that the Business World user is allowed to use the web services at all.'),
                ],
                $response->status === 404 => [Craft::t('erpy', 'The base URL or the resource name is wrong. Unit4 estates rarely expose the same resource names — ask whoever configured yours which ones exist.')],
                default => [],
            });
        }

        return HealthResult::pass(Craft::t('erpy', 'Connected to Unit4.'), [
            Craft::t('erpy', 'Company') => (string)$this->setting('company'),
            Craft::t('erpy', 'Resource tested') => $resource,
        ]);
    }

    // ---------------------------------------------------------------------------------------
    // Pull
    // ---------------------------------------------------------------------------------------

    protected function fetchProducts(FetchCriteria $criteria): Page
    {
        return $this->page((string)$this->setting('productsResource', 'v1/products'), $criteria, Entity::PRODUCT, function(array $row): ErpProduct {
            $status = $this->productStatus($row);

            return new ErpProduct([
                'sku' => (string)($row['productId'] ?? $row['id'] ?? $row['code'] ?? ''),
                'name' => (string)($row['name'] ?? $row['description'] ?? ''),
                'description' => $row['longDescription'] ?? null,
                'enabled' => $status['enabled'],
                'blocked' => $status['blocked'],
                'category' => $row['productGroup'] ?? $row['group'] ?? null,
                'unitOfMeasure' => $row['unit'] ?? null,
                'price' => isset($row['price']) ? (float)$row['price'] : null,
                'cost' => isset($row['costPrice']) ? (float)$row['costPrice'] : null,
                'remoteId' => (string)($row['id'] ?? $row['productId'] ?? ''),
                'remoteKey' => (string)($row['productId'] ?? ''),
                'modifiedAt' => $this->date($row['lastChanged'] ?? $row['modifiedDate'] ?? null),
                'raw' => $row,
            ]);
        });
    }

    protected function fetchInventory(FetchCriteria $criteria): Page
    {
        return $this->page((string)$this->setting('stockResource', 'v1/inventory/balances'), $criteria, Entity::INVENTORY, function(array $row): ErpStock {
            return new ErpStock([
                'sku' => (string)($row['productId'] ?? $row['product'] ?? ''),
                'warehouse' => $row['warehouse'] ?? $row['location'] ?? null,
                'onHand' => (float)($row['quantity'] ?? $row['balance'] ?? 0),
                'available' => isset($row['availableQuantity']) ? (float)$row['availableQuantity'] : null,
                'allocated' => isset($row['reservedQuantity']) ? (float)$row['reservedQuantity'] : null,
                'remoteId' => (string)($row['id'] ?? ''),
                'raw' => $row,
            ]);
        }, delta: false);
    }

    protected function fetchCustomers(FetchCriteria $criteria): Page
    {
        return $this->page((string)$this->setting('customersResource', 'v1/customers'), $criteria, Entity::CUSTOMER, function(array $row): ErpCustomer {
            return new ErpCustomer([
                'code' => (string)($row['customerId'] ?? $row['id'] ?? ''),
                'name' => (string)($row['name'] ?? ''),
                'email' => $row['email'] ?? null,
                'phone' => $row['phone'] ?? null,
                'enabled' => ($row['status'] ?? 'N') !== 'C',
                'onHold' => (bool)($row['blocked'] ?? false),
                'currency' => $row['currency'] ?? null,
                'paymentTermsCode' => $row['paymentTerms'] ?? null,
                'taxId' => $row['vatNumber'] ?? null,
                'creditLimit' => isset($row['creditLimit']) ? (float)$row['creditLimit'] : null,
                'balance' => isset($row['balance']) ? (float)$row['balance'] : null,
                'remoteId' => (string)($row['id'] ?? $row['customerId'] ?? ''),
                'remoteKey' => (string)($row['customerId'] ?? ''),
                'modifiedAt' => $this->date($row['lastChanged'] ?? $row['modifiedDate'] ?? null),
                'raw' => $row,
            ]);
        });
    }

    protected function fetchCredit(FetchCriteria $criteria): Page
    {
        return $this->page((string)$this->setting('customersResource', 'v1/customers'), $criteria, Entity::CREDIT, function(array $row): ErpCredit {
            return new ErpCredit([
                'customerCode' => (string)($row['customerId'] ?? $row['id'] ?? ''),
                'currency' => (string)($row['currency'] ?? 'EUR'),
                'creditLimit' => isset($row['creditLimit']) ? (float)$row['creditLimit'] : null,
                'balance' => (float)($row['balance'] ?? 0),
                'onHold' => (bool)($row['blocked'] ?? false),
                'raw' => $row,
            ]);
        }, delta: false);
    }

    protected function fetchOrderStatuses(FetchCriteria $criteria): Page
    {
        return $this->page((string)$this->setting('ordersResource', 'v1/salesorders'), $criteria, Entity::ORDER_STATUS, function(array $row): ErpOrderStatus {
            $status = (string)($row['status'] ?? '');

            return new ErpOrderStatus([
                'orderNumber' => (string)($row['customerReference'] ?? $row['externalReference'] ?? ''),
                'status' => $status,
                'statusCode' => $status,
                'isCancelled' => stripos($status, 'cancel') !== false,
                'isShipped' => stripos($status, 'deliver') !== false || stripos($status, 'shipped') !== false,
                'isInvoiced' => stripos($status, 'invoic') !== false,
                'isClosed' => stripos($status, 'closed') !== false || stripos($status, 'complet') !== false,
                'remoteId' => (string)($row['id'] ?? $row['orderId'] ?? ''),
                'remoteKey' => (string)($row['orderNumber'] ?? ''),
                'modifiedAt' => $this->date($row['lastChanged'] ?? null),
                'raw' => $row,
            ]);
        });
    }

    // ---------------------------------------------------------------------------------------
    // Push
    // ---------------------------------------------------------------------------------------

    protected function pushOrder(ErpOrder $document, ?string $remoteId = null): PushResult
    {
        if ($document->customerCode === null || $document->customerCode === '') {
            return PushResult::rejected(Craft::t('erpy', 'Unit4 needs a customer id. Set a guest customer code on the order mapping, or link this customer to a Unit4 account.'));
        }

        $resource = (string)$this->setting('ordersResource', 'v1/salesorders');
        $reference = mb_substr($document->orderNumber, 0, 50);

        // `customerReference` carries the Commerce order number, so a retried job asks before it
        // creates rather than leaving two sales orders behind.
        $existing = $this->findOrder($resource, $reference);

        if ($existing !== null && $remoteId === null) {
            return PushResult::alreadyExists(
                (string)($existing['id'] ?? $existing['orderId'] ?? $existing['orderNumber'] ?? ''),
                isset($existing['orderNumber']) ? (string)$existing['orderNumber'] : null,
            );
        }

        $lines = [];

        foreach ($document->lines as $line) {
            $lines[] = array_filter([
                'productId' => $line->sku,
                'quantity' => $line->quantity,
                'price' => $line->unitPrice,
                'description' => $line->description,
                'discountPercent' => $line->discountPercent,
            ], static fn($value) => $value !== null && $value !== '');
        }

        $payload = array_filter([
            'companyId' => (string)$this->setting('company'),
            'customerId' => $document->customerCode,
            'customerReference' => $reference,
            'orderDate' => ($document->orderedAt ?? new DateTime())->format('Y-m-d'),
            'currency' => $document->currency,
            'description' => $document->customerNote,
            'lines' => $lines,
        ], static fn($value) => $value !== null && $value !== '');

        foreach ($document->customFields as $fieldName => $value) {
            $payload[$fieldName] = $value;
        }

        $response = $this->transport()->post($resource, $payload);

        if (!$response->ok()) {
            return $response->status >= 400 && $response->status < 500
                ? PushResult::rejected($response->errorMessage(), $response->json_())
                : PushResult::failed($response->errorMessage(), $response->json_());
        }

        $id = (string)($response->at('id') ?? $response->at('orderId') ?? '');
        $number = (string)($response->at('orderNumber') ?? '');

        return $id !== '' || $number !== ''
            ? PushResult::ok($id ?: $number, $number ?: null, $response->json_())
            : PushResult::failed(Craft::t('erpy', 'Unit4 accepted the order but returned no identifier.'));
    }

    /**
     * The sales order already carrying this reference, if Unit4 has one.
     *
     * The reference is sent as a query filter, but every returned row is checked against it too:
     * an estate that does not filter on `customerReference` ignores the parameter and answers
     * with its first page of orders, and taking the first of those as "this order" would mark a
     * sale delivered that never was. A lookup that fails returns null and the order is created,
     * which is what happened before the check existed.
     */
    private function findOrder(string $resource, string $reference): ?array
    {
        if ($resource === '' || $reference === '') {
            return null;
        }

        $response = $this->transport()->get($resource, $this->companyQuery([
            'customerReference' => $reference,
            'pageSize' => 10,
        ]));

        if (!$response->ok()) {
            return null;
        }

        $body = $response->json_();
        $rows = $body['data'] ?? $body['items'] ?? $body['value'] ?? $body['results'] ?? $body;

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && (string)($row['customerReference'] ?? $row['externalReference'] ?? '') === $reference) {
                return $row;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------------------------------
    // Plumbing
    // ---------------------------------------------------------------------------------------

    /**
     * Whether a product is sellable, from whichever status field this estate's resource has.
     *
     * Unit4's own convention is a one-letter `status`: `N` active, `P` parked (temporarily
     * stopped), `C` closed. Some resources spell it out, and some expose booleans instead —
     * `active`/`isActive`, `blocked`, `closed`. Every one present is read and any that says no
     * wins; only a row carrying none of them is taken as enabled. A different field entirely is
     * a mapping rule targeting `enabled`.
     *
     * @return array{enabled: bool, blocked: bool}
     */
    private function productStatus(array $row): array
    {
        $enabled = true;
        $blocked = false;

        if (isset($row['status']) && is_scalar($row['status'])) {
            $status = strtolower(trim((string)$row['status']));

            if (in_array($status, ['c', 'closed', 'inactive', 'discontinued'], true)) {
                $enabled = false;
                $blocked = true;
            } elseif (in_array($status, ['p', 'parked', 'blocked', 'suspended'], true)) {
                $enabled = false;
            }
        }

        foreach (['active', 'isActive'] as $field) {
            if (array_key_exists($field, $row) && $row[$field] !== null && !$this->truthy($row[$field])) {
                $enabled = false;
            }
        }

        foreach (['blocked', 'isBlocked', 'closed', 'isClosed'] as $field) {
            if (array_key_exists($field, $row) && $this->truthy($row[$field])) {
                $enabled = false;
                $blocked = true;
            }
        }

        return ['enabled' => $enabled, 'blocked' => $blocked];
    }

    /** A boolean as Unit4 sends one: a real bool, 1/0, or "true"/"false". */
    private function truthy(mixed $value): bool
    {
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['true', '1', 'yes', 'y'], true);
        }

        return (bool)$value;
    }

    private function page(string $resource, FetchCriteria $criteria, string $entity, callable $make, bool $delta = true): Page
    {
        if ($resource === '') {
            $this->note(Craft::t('erpy', 'No resource path is configured for this entity, so nothing was read.'));

            return Page::empty();
        }

        $pageSize = $this->pageSize($entity, $criteria);
        $pageNumber = (int)($criteria->cursor ?? 1) ?: 1;

        $query = $this->companyQuery(array_merge([
            'pageSize' => $pageSize,
            'page' => $pageNumber,
        ], $criteria->filters));

        $sinceParam = trim((string)$this->setting('modifiedSinceParam', 'lastChangedFrom'));

        if ($delta && $criteria->since instanceof DateTimeInterface) {
            if ($sinceParam !== '') {
                // The `Z` is a promise that the time is UTC, so it has to be made true rather
                // than printed next to a site-local time.
                $since = DateTime::createFromInterface($criteria->since)->setTimezone(new \DateTimeZone('UTC'));
                $query[$sinceParam] = $since->format('Y-m-d\TH:i:s\Z');
            } elseif ($pageNumber === 1) {
                $this->note(Craft::t('erpy', 'No changed-since parameter is configured, so this delta sync read everything.'));
            }
        }

        $response = $this->transport()->get($resource, $query);

        if (!$response->ok()) {
            throw new \RuntimeException(sprintf(
                'Unit4 refused to read %s: %s',
                $resource,
                $response->errorMessage(),
            ));
        }

        // Unit4 wraps collections differently across resources and releases; these are the
        // shapes it actually uses, in the order they are worth trying.
        $body = $response->json_();
        $rows = $body['data'] ?? $body['items'] ?? $body['value'] ?? $body['results'] ?? $body;

        if (!is_array($rows)) {
            $rows = [];
        }

        $items = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $items[] = $make($row);
            }
        }

        return new Page($items, count($rows) >= $pageSize ? (string)($pageNumber + 1) : null);
    }

    private function companyQuery(array $query): array
    {
        $company = (string)$this->setting('company', '');

        if ($company !== '') {
            $query['companyId'] = $company;
        }

        return $query;
    }

    private function date(mixed $value): ?DateTime
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return new DateTime($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
