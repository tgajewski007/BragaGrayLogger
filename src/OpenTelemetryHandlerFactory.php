<?php
namespace braga\graylogger;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Monolog\Handler\HandlerInterface;
use Monolog\Level;
use OpenTelemetry\Contrib\Logs\Monolog\Handler;
use OpenTelemetry\Contrib\Otlp\LogsExporter;
use OpenTelemetry\SDK\Common\Export\Http\PsrTransportFactory;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;

/** @internal */
final class OpenTelemetryHandlerFactory
{
	public static function create(OpenTelemetryConfig $config): HandlerInterface
	{
		$client = new Client(['timeout' => $config->getTimeout(), 'allow_redirects' => false]);
		$httpFactory = new HttpFactory();
		$transport = (new PsrTransportFactory($client, $httpFactory, $httpFactory))->create(
			$config->getEndpoint(), 'application/x-protobuf', [], null, $config->getTimeout(), 100, 0
		);
		$provider = LoggerProvider::builder()
			->addLogRecordProcessor(new SimpleLogRecordProcessor(new LogsExporter($transport)))
			->build();
		return new Handler($provider, Level::Debug);
	}
}
