<?php
namespace braga\graylogger;
use Gelf\Publisher;
use Gelf\Transport\TcpTransport;
use Monolog\Handler\FingersCrossed\ErrorLevelActivationStrategy;
use Monolog\Handler\FingersCrossedHandler;
use Monolog\Handler\GelfHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\HandlerInterface;
class Factory
{
	// -----------------------------------------------------------------------------------------------------------------
	public static string $errorCodePrefix = "BG";
	private static ?LoggerConfig $config = null;
	public static ?string $userNameContex;
	public static ?string $uniqUserId;
	public static ?string $sessionId;
	// -----------------------------------------------------------------------------------------------------------------
	public static function setStartupConfig(LoggerConfig $config)
	{
		if($config instanceof OpenTelemetryConfig)
		{
			self::$config = $config;
		}
		elseif($config instanceof GrayLoggerConfig)
		{
			self::$config = $config;
		}
		else
		{
			throw new \InvalidArgumentException('Unsupported logger configuration: ' . get_class($config));
		}
		self::$errorCodePrefix = $config->getErrorCodePrefix();
	}
	// -----------------------------------------------------------------------------------------------------------------
	public static function setUserNameContext($userName, $uniqUserId = null, $sessionId = null)
	{
		self::$userNameContex = $userName;
		self::$uniqUserId = $uniqUserId;
		self::$sessionId = $sessionId;
	}
	// -----------------------------------------------------------------------------------------------------------------
	public static function setSessionId(string $sessionId)
	{
		self::$sessionId = $sessionId;
	}
	// -----------------------------------------------------------------------------------------------------------------
	// True Singleton privatization
	private function __construct()
	{
	}
	// -----------------------------------------------------------------------------------------------------------------
	private function __clone()
	{
	}
	// -----------------------------------------------------------------------------------------------------------------
	/** @var LoggerService[] */
	private static $instances = array();
	// -----------------------------------------------------------------------------------------------------------------
	public static function getInstance($name): LoggerService
	{
		$config = self::$config;
		if($config === null)
		{
			throw new \LogicException('Logger startup configuration is required.');
		}
		if(!array_key_exists($name, self::$instances))
		{
			$logHandlers = array();
			$activationStrategy = new ErrorLevelActivationStrategy($config->getLogLevel());
			if($config instanceof OpenTelemetryConfig)
			{
				$handler = self::createOpenTelemetryHandler($config);
			}
			elseif($config instanceof GrayLoggerConfig)
			{
				$handler = self::createGraylogHandler($config);
			}
			else
			{
				throw new \InvalidArgumentException('Unsupported logger configuration: ' . get_class($config));
			}
			if($handler !== null)
			{
				$logHandlers[] = new FingersCrossedHandler($handler, $activationStrategy);
			}
			$fileLogPath = $config->getFileLogPath();
			if(!empty($fileLogPath))
			{
				$handler = new StreamHandler(sprintf($fileLogPath, mb_strtolower($name), date("Y-m-d")));
				$logHandlers[] = new FingersCrossedHandler($handler, $activationStrategy);
			}

			$logger = new LoggerService($name, $logHandlers);
			self::$instances[$name] = $logger;
		}
		return self::$instances[$name];
	}
	// -----------------------------------------------------------------------------------------------------------------
	private static function createOpenTelemetryHandler(OpenTelemetryConfig $config): HandlerInterface
	{
		return OpenTelemetryHandlerFactory::create($config);
	}
	// -----------------------------------------------------------------------------------------------------------------
	private static function createGraylogHandler(GrayLoggerConfig $config): ?HandlerInterface
	{
		$host = $config->getGelfHost();
		if(empty($host))
		{
			return null;
		}
		$port = $config->getGelfPort();
		$transport = empty($port) ? new TcpTransport($host) : new TcpTransport($host, $port);
		return new GelfHandler(new Publisher($transport));
	}
	// -----------------------------------------------------------------------------------------------------------------
}
