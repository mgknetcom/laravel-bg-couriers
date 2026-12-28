<?php

namespace Mgknetcom\BgCouriers\Exceptions;

/** Network error, timeout or a 5xx answer. Safe to retry later. */
class CourierUnavailable extends CourierException {}
