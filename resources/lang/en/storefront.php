<?php

// Phase 4 – W2-C: online storefront (swatches, notify me, guest checkout,
// order lookup, shipment tracking, WhatsApp, SEO).
return [
    // Swatches
    'sold_out' => 'Sold out',
    'choose_size' => 'Choose a size',
    'choose_attribute' => 'Choose :name',

    // Notify me when available
    'notify_title' => 'Notify me when available',
    'notify_hint' => 'Leave your email and we will write as soon as this size is back.',
    'notify_button' => 'Notify me',
    'email' => 'Email',
    'notify_email_invalid' => 'Enter a valid email.',
    'notify_failed' => 'Something went wrong, please try again.',
    'notify_saved' => 'Done! We will email you as soon as it is back.',
    'notify_variant_required' => 'Choose a colour and size first.',
    'notify_in_stock' => 'This size is available now, you can order it.',
    'notify_mail_subject' => ':product is back in stock!',
    'notify_mail_title' => 'The item you were waiting for is back',
    'notify_mail_body' => ':product is available again at :store. Quantities are limited.',
    'notify_mail_button' => 'Order now',
    'notify_mail_footer' => 'You asked us to tell you when this item is back. We will not email you again for this request.',

    // Guest checkout
    'guest_continue' => 'Continue as guest',
    'guest_continue_hint' => 'Cash on delivery only. Follow your order with its number and your phone.',
    'guest_notice' => 'Ordering as a guest: cash on delivery.',
    'guest_login_instead' => 'Have an account? Sign in',
    'email_optional' => 'Email (optional, for the order confirmation)',
    'guest_cod_only' => 'Guest orders are cash on delivery only.',
    'guest_phone_invalid' => 'Enter a valid Egyptian mobile number (11 digits starting with 010, 011, 012 or 015).',
    'guest_daily_cap' => 'This phone number reached today\'s order limit. Contact us if you need another order.',
    'coupon_needs_login' => 'This coupon needs you to sign in.',

    // Order lookup
    'lookup_title' => 'Track your order',
    'lookup_hint' => 'Enter the order number and the mobile number you ordered with.',
    'lookup_button' => 'Find order',
    'lookup_not_found' => 'No order matches this number and phone. Check them and try again.',
    'order_number' => 'Order number',
    'status_pending' => 'Awaiting confirmation',
    'status_confirmed' => 'Confirmed',
    'status_shipped' => 'Shipped',
    'status_delivered' => 'Delivered',
    'status_cancelled' => 'Cancelled',
    // Shipment tracking
    'shipment_title' => 'Shipment',
    'carrier' => 'Carrier',
    'tracking_number' => 'Tracking number',
    'track_shipment' => 'Track shipment',
    'tracking_cancelled_order' => 'This order is cancelled; shipping details cannot be added.',
    'shipped_mail_subject' => 'Your order :ref has shipped',
    'shipped_mail_title' => 'Your order is on its way',
    'shipped_mail_body' => 'Your order :ref from :store has been shipped. Shipment details are below.',
    // WhatsApp
    'wa_button' => 'Chat with us on WhatsApp',
    'wa_general_message' => 'Hello :store, I have a question.',
    'wa_product_message' => 'Hello, I have a question about this product: :product',
    'whatsapp_invalid' => 'The WhatsApp number is not valid. Use 01001234567 or the country code, e.g. +966…',
    'wa_confirm_hello' => 'Hello :name,',
    'wa_confirm_customer' => 'there',
    'wa_confirm_intro' => 'This is :store. We would like to confirm your order :ref:',
    'wa_confirm_items' => 'Items: :count',
    'wa_confirm_total' => 'Total: :total :currency',
    'wa_confirm_cod' => '(cash on delivery)',
    'wa_confirm_address' => 'Address: :address',
    'wa_confirm_ask' => 'If everything is correct, reply "OK" and we will prepare it for shipping.',
];
