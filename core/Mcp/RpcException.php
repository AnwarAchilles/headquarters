<?php

namespace Headquarters\Mcp;

/** A JSON-RPC error with a protocol code (-32602 invalid params, -32601 method not found, ...). */
class RpcException extends \Exception
{
  public function __construct(int $code, string $message, public mixed $data = null)
  {
    parent::__construct($message, $code);
  }
}
