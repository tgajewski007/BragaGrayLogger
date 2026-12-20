<?php
namespace braga\graylogger;

use Monolog\Level;

/** Configuration for an OTLP/HTTP logs endpoint (the URL includes /v1/logs). */
class OpenTelemetryConfig extends GrayLoggerConfig
{
	private string $endpoint;
	private float $timeout;

	public function __construct($errorCodePrefix, string $endpoint, $logLevel = Level::Notice, $fileLogPath = null, float $timeout = 5.0)
	{
		$parts = parse_url($endpoint);
		if($parts === false || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']))
		{
			throw new \InvalidArgumentException('The OTLP endpoint must be an HTTP(S) URL without credentials or a fragment.');
		}
		if(!is_finite($timeout) || $timeout <= 0)
		{
			throw new \InvalidArgumentException('The OTLP timeout must be greater than zero.');
		}
		parent::__construct($errorCodePrefix, null, null, $logLevel, $fileLogPath);
		$this->endpoint = $endpoint;
		$this->timeout = $timeout;
	}

	public function getEndpoint(): string
	{
		return $this->endpoint;
	}

	public function getTimeout(): float
	{
		return $this->timeout;
	}
}
