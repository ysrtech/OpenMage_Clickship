<?php

class Clickship_Rates_Model_Source_Show
{
    public function toOptionArray()
    {
        $h = Mage::helper('clickship_rates');
        return [
            ['value' => 'cheapest', 'label' => $h->__('The cheapest service')],
            ['value' => 'all', 'label' => $h->__('Every service (the customer chooses)')],
        ];
    }
}
