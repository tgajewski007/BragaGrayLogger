<?php
namespace braga\graylogger;

/** Common settings used by every logger configuration. */
interface LoggerConfig
{
	public function getErrorCodePrefix();
	public function getLogLevel();
	public function getFileLogPath();
}
