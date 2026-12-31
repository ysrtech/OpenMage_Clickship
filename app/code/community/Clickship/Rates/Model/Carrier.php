<?php

/**
 * ClickShip real-time rates (carrier clickship_rates).
 *
 * Posts the cart (origin, destination, items) to ClickShip and offers the cheapest service or
 * every service. Optional free-shipping promotion (settings, was hard-coded at $89 / $20): from
 * the order amount, free when the rate is at most the credit, else the rate minus the credit.
 * Prices come back in CAD; a website with another base currency gets them converted.
 */
class Clickship_Rates_Model_Carrier extends Mage_Shipping_Model_Carrier_Abstract implements Mage_Shipping_Model_Carrier_Interface
{
    protected $_code = 'clickship_rates';

    public const METHOD_PROMO = 'promo';

    public function collectRates(Mage_Shipping_Model_Rate_Request $request)
    {
        if (!$this->getConfigFlag('active')) {
            return false;
        }
        $marketplaceId = trim((string) $this->getConfigData('marketplace_id'));
        if ($marketplaceId === '') {
            return false;
        }
        $result = Mage::getModel('shipping/rate_result');
        $services = $this->_fetchRates($request, $marketplaceId);
        if (!$services) {
            if ($this->getConfigFlag('showmethod')) {
                $error = Mage::getModel('shipping/rate_result_error');
                $error->setCarrier($this->_code)->setCarrierTitle($this->getConfigData('title'))
                    ->setErrorMessage($this->getConfigData('specificerrmsg'));
                $result->append($error);
                return $result;
            }
            return false;
        }
        usort($services, function ($a, $b) {
            return (float) $a['total_price'] <=> (float) $b['total_price'];
        });
        if ($this->getConfigData('show') !== 'all') {
            $services = [reset($services)];
        }

        $orderAmount = (float) $request->getPackageValue();
        $promo = $this->getConfigFlag('promo_enabled') && $orderAmount >= (float) $this->getConfigData('promo_threshold');
        $credit = $this->_promoCredit($orderAmount);
        foreach ($services as $service) {
            $price = $this->_toBaseCurrency((float) $service['total_price'], (string) ($service['currency'] ?? 'CAD'), $request);
            $method = Mage::getModel('shipping/rate_result_method');
            $method->setCarrier($this->_code)
                ->setCarrierTitle($this->getConfigData('title'))
                ->setCost($price);
            if ($promo) {
                $method->setMethod(count($services) > 1 ? self::METHOD_PROMO . '_' . $service['service_code'] : self::METHOD_PROMO)
                    ->setMethodTitle($price <= $credit
                        ? (string) $this->getConfigData('promo_free_title')
                        : (string) $this->getConfigData('promo_credit_title') . (count($services) > 1 ? ' (' . $service['service_name'] . ')' : ''))
                    ->setPrice(max(0.0, round($price - $credit, 2)));
            } else {
                $method->setMethod((string) $service['service_code'])
                    ->setMethodTitle((string) $service['service_name'] . $this->_transit($service))
                    ->setPrice($price);
            }
            $result->append($method);
        }
        return $result;
    }

    /** The promotion's credit: a percent of the order amount when that is set, else the fixed credit. */
    protected function _promoCredit($orderAmount)
    {
        $percent = (float) $this->getConfigData('promo_credit_percent');
        if ($percent > 0) {
            return max(0.0, round($orderAmount * $percent / 100, 2));
        }
        return max(0.0, (float) $this->getConfigData('promo_credit'));
    }

    public function getAllowedMethods()
    {
        return [$this->_code => $this->getConfigData('name')];
    }

    public function isTrackingAvailable()
    {
        return false;
    }

    // ---- API ---------------------------------------------------------------------------

    /**
     * @return array[] ClickShip services (service_code, service_name, total_price, currency, transitDays)
     */
    protected function _fetchRates(Mage_Shipping_Model_Rate_Request $request, $marketplaceId)
    {
        $payload = [
            'origin'      => $this->_origin($request),
            'destination' => $this->_destination($request),
            'items'       => $this->_items($request),
        ];
        if (!$payload['items'] || empty($payload['destination']['postal_code']) && empty($payload['destination']['country'])) {
            return [];
        }
        $json = json_encode($payload);
        $cacheKey = 'clickship_rates_' . md5($marketplaceId . $json);
        $cache = Mage::app()->getCache();
        $cached = $cache->load($cacheKey);
        if ($cached !== false) {
            return json_decode($cached, true) ?: [];
        }
        try {
            $ch = curl_init(rtrim((string) $this->getConfigData('api_url'), '/') . '/' . rawurlencode($marketplaceId));
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $json,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => max(3, (int) $this->getConfigData('timeout')),
            ]);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            $body = is_string($raw) ? json_decode($raw, true) : null;
            if ($status !== 200 || !is_array($body) || ($body['result'] ?? '') !== 'SUCCESS' || empty($body['data'])) {
                Mage::log(sprintf('ClickShip: HTTP %d %s %s', $status, $error, mb_substr((string) $raw, 0, 500)), Zend_Log::WARN, 'clickship.log');
                return [];
            }
            $services = array_values(array_filter($body['data'], function ($s) {
                return isset($s['service_code'], $s['total_price']) && is_numeric($s['total_price']);
            }));
            $cache->save(json_encode($services), $cacheKey, ['CLICKSHIP_RATES'], max(60, (int) $this->getConfigData('cache_minutes') * 60));
            return $services;
        } catch (Exception $e) {
            Mage::log('ClickShip: ' . $e->getMessage(), Zend_Log::WARN, 'clickship.log');
            return [];
        }
    }

    protected function _transit(array $service)
    {
        $days = (int) ($service['transitDays'] ?? 0);
        return $days > 0 ? ' ' . Mage::helper('clickship_rates')->__('(%d business days)', $days + 1) : '';
    }

    protected function _toBaseCurrency($amount, $currency, Mage_Shipping_Model_Rate_Request $request)
    {
        $base = (string) $request->getBaseCurrency()?->getCode() ?: (string) Mage::app()->getStore($request->getStoreId())->getBaseCurrencyCode();
        if ($currency === '' || $currency === $base) {
            return round($amount, 2);
        }
        try {
            $rate = Mage::getModel('directory/currency')->load($currency)->getAnyRate($base);
            if ($rate) {
                return round($amount * (float) $rate, 2);
            }
        } catch (Exception $e) {
        }
        Mage::log("ClickShip: no $currency to $base rate, price used as is", Zend_Log::WARN, 'clickship.log');
        return round($amount, 2);
    }

    // ---- request -------------------------------------------------------------------------

    protected function _items(Mage_Shipping_Model_Rate_Request $request)
    {
        $items = [];
        $legacy = $this->_legacyIds();
        foreach ((array) $request->getAllItems() as $item) {
            if ($item->getParentItem() || $item->getProduct()?->isVirtual()) {
                continue;
            }
            $productId = (int) $item->getProductId();
            $items[] = [
                'title'      => (string) $item->getName(),
                'quantity'   => (float) $item->getQty(),
                'product_id' => (string) ($legacy[$productId] ?? $productId),
                'sku'        => (string) $item->getSku(),
                'weight'     => (float) $item->getWeight(),
                'price'      => (float) $item->getBasePrice(),
            ];
        }
        return $items;
    }

    /**
     * New product id => the legacy site's id, from the data import (capital_merge_map), so
     * ClickShip finds the products it knows until its catalog is synced with this site.
     */
    protected function _legacyIds()
    {
        $source = trim((string) $this->getConfigData('legacy_id_map'));
        if ($source === '') {
            return [];
        }
        $resource = Mage::getSingleton('core/resource');
        $read = $resource->getConnection('core_read');
        $table = $resource->getTableName('capital_merge_map');
        if (!$read->isTableExists($table)) {
            return [];
        }
        return array_map('intval', $read->fetchPairs($read->select()->from($table, ['target_id', 'source_id'])
            ->where('source = ?', $source)->where('entity = ?', 'product')));
    }

    protected function _destination(Mage_Shipping_Model_Rate_Request $request)
    {
        $street = explode("\n", (string) $request->getDestStreet());
        $destination = [
            'name'         => 'Customer',
            'company_name' => 'Customer',
            'email'        => 'no-reply@clickship.com',
            'phone'        => '0000000000',
            'address1'     => (string) ($street[0] ?? ''),
            'address2'     => (string) ($street[1] ?? ''),
            'city'         => (string) $request->getDestCity(),
            'province'     => (string) $request->getDestRegionCode(),
            'country'      => (string) $request->getDestCountryId(),
            'postal_code'  => strtoupper(str_replace(' ', '', (string) $request->getDestPostcode())),
        ];
        $customer = Mage::getSingleton('customer/session')->getCustomer();
        if ($customer && $customer->getId()) {
            $destination['name'] = $destination['company_name'] = trim($customer->getName());
            $destination['email'] = (string) $customer->getEmail();
            $billing = $customer->getDefaultBillingAddress();
            if ($billing && $billing->getTelephone()) {
                $destination['phone'] = (string) $billing->getTelephone();
            }
        }
        return $destination;
    }

    protected function _origin(Mage_Shipping_Model_Rate_Request $request)
    {
        $store = $request->getStoreId();
        $name = (string) Mage::getStoreConfig('general/store_information/name', $store);
        $region = Mage::getModel('directory/region')->load((int) Mage::getStoreConfig('shipping/origin/region_id', $store));
        return [
            'name'         => $name,
            'company_name' => $name,
            'address1'     => (string) Mage::getStoreConfig('shipping/origin/street_line1', $store),
            'address2'     => (string) Mage::getStoreConfig('shipping/origin/street_line2', $store),
            'city'         => (string) Mage::getStoreConfig('shipping/origin/city', $store),
            'province'     => (string) ($region->getName() ?: $region->getCode()),
            'country'      => (string) Mage::getStoreConfig('shipping/origin/country_id', $store),
            'postal_code'  => strtoupper(str_replace(' ', '', (string) Mage::getStoreConfig('shipping/origin/postcode', $store))),
            'phone'        => (string) (Mage::getStoreConfig('general/store_information/phone', $store) ?: '0000000000'),
            'email'        => 'no-reply@clickship.com',
        ];
    }
}
