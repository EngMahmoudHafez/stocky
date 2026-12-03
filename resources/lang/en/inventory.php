<?php

return [
    'warehouse_denied' => 'You do not have access to this warehouse/branch.',
    'return_exists' => 'A purchase that has a return cannot be edited or deleted. Delete the return first.',
    'return_exceeds' => 'Return quantity for :item is more than what is left on the purchase (left: :left).',
    'return_not_in_purchase' => 'Item :item is not on this purchase.',
    'return_quantity_required' => 'Enter a return quantity for at least one item.',
    'purchase_required' => 'Choose the purchase the goods are returned from.',
    'has_stock' => 'Cannot delete :item: it still has stock (:qty). Bring the stock to zero with an adjustment first.',
    'has_open_transfer' => 'Cannot delete :item: it is on an open stock transfer that has not been received.',
    'warehouse_has_stock' => 'Cannot delete warehouse :item: it still holds stock (:count items). Move or zero the stock first.',
    'warehouse_open_transfer' => 'Cannot delete warehouse :item: it has open stock transfers.',
    'unit_in_use' => 'Cannot change the conversion of unit :item: products or documents use it. Create a new unit instead.',
    'opening_negative' => 'Row :row: quantity cannot be negative.',
    'opening_note' => 'Opening stock import — the file quantity is the final balance',
];
