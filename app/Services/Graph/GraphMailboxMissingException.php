<?php

namespace App\Services\Graph;

/** No mailbox is configured, so Graph was never asked to send. */
class GraphMailboxMissingException extends GraphClientException {}
