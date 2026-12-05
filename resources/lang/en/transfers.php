<?php

return [
    'empty' => 'Add at least one line to the transfer.',
    'invalid_stock' => 'Check the unit, product, and quantity at the source warehouse.',
    'insufficient_stock' => 'The source warehouse has less stock than the requested quantity.',
    'stale_receipt' => 'The receipt changed. Refresh the transfer and check the remaining quantities.',
    'missing_counts' => 'Enter a physical count for every outstanding line.',
    'notes_required' => 'Enter a reason for rejecting the transfer or receiving no stock.',
    'dispatched_locked' => 'A dispatched transfer has a stock and receipt history and cannot be edited or deleted.',
    'batch_workflow' => 'Batch-tracked products use the batch transfer workflow.',
    'not_resolvable' => 'This transfer is not waiting to be resolved, or it changed. Refresh the page.',
    'resolve_every_line' => 'Choose for every outstanding line: return to the source or write off as transit loss.',
    'loss_reason_required' => 'Enter a reason for the transit loss.',
];
