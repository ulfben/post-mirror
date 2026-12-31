<?php

/**
 * Call the plugin's REST handlers the way WordPress's REST server does.
 */

function pmir_test_route_prepare($request)
{
    return pmir_route_prepare($request);
}

function pmir_test_route_images($request)
{
    return pmir_route_images($request);
}
