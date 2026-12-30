<?php

/**
 * Call the plugin's REST handlers the way WordPress's REST server does.
 */

function pmir_test_route_prepare($request)
{
    $valid = pmir_validate_prepare_route($request);
    if (is_wp_error($valid)) {
        $data = $valid->get_error_data();
        $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 400;
        return new WP_REST_Response(['error' => $valid->get_error_message()], $status);
    }
    return pmir_route_prepare($request);
}

function pmir_test_route_images($request)
{
    $valid = pmir_validate_images_route($request);
    if (is_wp_error($valid)) {
        $data = $valid->get_error_data();
        $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 400;
        return new WP_REST_Response(['error' => $valid->get_error_message()], $status);
    }
    return pmir_route_images($request);
}
