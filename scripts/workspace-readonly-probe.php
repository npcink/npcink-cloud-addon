<?php
/** Development-only WP-CLI probe. No registry changes survive the CLI process. */
use WordPress\AI\Experiments\AI_Workspace\Prompt_Model_Client;
use WordPress\AiClient\Messages\DTO\{MessagePart, ModelMessage, UserMessage};
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\{ModelMetadata, SupportedOption};
use WordPress\AiClient\Providers\Models\Enums\{CapabilityEnum, OptionEnum};
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\{Candidate, GenerativeAiResult, TokenUsage};
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use WordPress\AiClient\Tools\DTO\FunctionCall;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'cli' !== PHP_SAPI ) {
	exit;
}
$workspace = WP_PLUGIN_DIR . '/ai/includes/Experiments/AI_Workspace/';
require_once $workspace . 'Model_Client_Interface.php';
require_once $workspace . 'Prompt_Model_Client.php';
require_once getenv( 'PROBE_ADDON' ) . '/includes/class-cloud-wordpress-ai-scene-model.php';

function probe_check( $ok, $stage ) {
	if ( ! $ok ) {
		throw new RuntimeException( $stage );
	}
}

final class Workspace_Probe_Model extends Npcink_Cloud_WordPress_AI_Scene_Model implements ModelInterface, TextGenerationModelInterface {
	private $pending = null;
	private $round = 0;

	public function generateTextResult( array $prompt ): GenerativeAiResult {
		$round = ++$this->round;
		$tools = $this->config->getFunctionDeclarations();
		$name = WP_AI_Client_Ability_Function_Resolver::ability_name_to_function_name( 'probe/read-code' );
		probe_check( $round <= 2 && count( $prompt ) === 2 * $round - 1 && count( $tools ) === 1 && $tools[0]->getName() === $name, 'declaration' );
		$input = array(
			array( 'role' => 'system', 'content' => $this->config->getSystemInstruction() ),
			array( 'role' => 'user', 'content' => $prompt[0]->getParts()[0]->getText() ),
		);
		if ( 2 === $round ) {
			$call = $prompt[1]->getParts()[0]->getFunctionCall();
			$reply = $prompt[2]->getParts()[0]->getFunctionResponse();
			probe_check( $call && $reply && $this->pending === $call->getId() && $reply->getId() === $this->pending && $name === $reply->getName() && $name === $call->getName(), 'pairing' );
			$input[] = array( 'type' => 'function_call', 'call_id' => $this->pending, 'name' => $name, 'arguments' => wp_json_encode( (object) $call->getArgs() ) );
			$input[] = array( 'type' => 'function_call_output', 'call_id' => $this->pending, 'output' => wp_json_encode( $reply->getResponse() ) );
		}
		$tool = array( 'type' => 'function', 'name' => $name, 'description' => $tools[0]->getDescription(), 'parameters' => $tools[0]->getParameters() );
		$process = proc_open( array( getenv( 'PROBE_PYTHON' ), '-m', 'scripts.workspace_readonly_probe' ), array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), STDERR ), $pipes, getenv( 'PROBE_CLOUD' ) );
		fwrite( $pipes[0], wp_json_encode( array( 'input' => $input, 'tools' => array( $tool ) ) ) );
		fclose( $pipes[0] );
		$data = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		probe_check( 0 === proc_close( $process ), 'provider' );
		$result = json_decode( $data, true, 16, JSON_THROW_ON_ERROR );
		WP_CLI::log( 'Round ' . $round . ': ' . $result['finish'] . ', tokens ' . implode( '/', $result['usage'] ) );
		if ( 1 === $round ) {
			probe_check( 'tool_calls' === $result['finish'] && 1 === count( $result['calls'] ) && '' === trim( $result['text'] ), 'expected one structured call' );
			$c = $result['calls'][0];
			probe_check( $name === $c['function']['name'] && preg_match( '/^\s*\{\s*\}\s*$/D', $c['function']['arguments'] ) && '' !== trim( $c['id'] ), 'invalid call' );
			$this->pending = $c['id'];
			$part = new FunctionCall( $this->pending, $name, array() );
			$reason = FinishReasonEnum::toolCalls();
		} else {
			probe_check( 'stop' === $result['finish'] && array() === $result['calls'], 'unexpected follow-up' );
			$part = $result['text'];
			$reason = FinishReasonEnum::stop();
		}
		return new GenerativeAiResult( wp_generate_uuid4(), array( new Candidate( new ModelMessage( array( new MessagePart( $part ) ) ), $reason ) ), new TokenUsage( ...array_merge( $result['usage'], array( array_sum( $result['usage'] ) ) ) ), $this->provider_metadata, $this->metadata );
	}
}

require_once getenv( 'PROBE_ADDON' ) . '/includes/class-cloud-runtime-request-guards.php';
$rejected = Npcink_Cloud_Runtime_Request_Guards::normalize_wordpress_ai_connector_request(
	array(
		'contract_version' => 'cloud_connector_runtime.v1',
		'operation_contract' => array(
			'contract_version' => 'wordpress_operation.v1',
			'task' => 'text_generation',
			'request' => array( 'source_text' => 'fixture', 'tools' => array() ),
		),
	), 'fixture', 'https://example.invalid', 'probe'
);
probe_check( is_wp_error( $rejected ) && 'cloud_wp_ai_connector_text_fields_forbidden' === $rejected->get_error_code(), 'text contract changed' );
$code = (string) random_int( 100000, 999999 );
$reads = 0;
final class Workspace_Probe_Provider implements \WordPress\AiClient\Providers\Contracts\ProviderInterface {
	public static function metadata(): ProviderMetadata {
		return new ProviderMetadata( 'local-probe', 'Local probe', ProviderTypeEnum::server() );
	}
	public static function model( string $id, ?\WordPress\AiClient\Providers\Models\DTO\ModelConfig $config = null ): ModelInterface {
		throw new LogicException( 'Explicit model required' );
	}
	public static function availability(): \WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface {
		return new class implements \WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface {
			public function isConfigured(): bool { return true; }
		};
	}
	public static function modelMetadataDirectory(): \WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface {
		return new class implements \WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface {
			public function listModelMetadata(): array { return array(); }
			public function hasModelMetadata( string $id ): bool { return false; }
			public function getModelMetadata( string $id ): ModelMetadata { throw new LogicException( 'No discovery' ); }
		};
	}
}
\WordPress\AiClient\AiClient::defaultRegistry()->registerProvider( Workspace_Probe_Provider::class );
add_action( 'wp_abilities_api_init', static function () use ( $code, &$reads ) {
	wp_register_ability( 'probe/read-code', array(
		'label' => 'Read fixture code', 'description' => 'Read the current verification code. Takes no arguments.', 'category' => 'site',
		'meta' => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'open_world' => false ) ),
		'permission_callback' => static fn() => defined( 'WP_CLI' ) && WP_CLI,
		'execute_callback' => static function () use ( $code, &$reads ) {
			++$reads;
			return array( 'code_value' => $code );
		},
	) );
} );
probe_check( wp_get_ability( 'probe/read-code' ), 'registration' );
$client = new class extends Prompt_Model_Client {
	private $probe;
	protected function prepare_builder( $builder, array $ability_names, string $system_instruction ) {
		$this->probe ??= new Workspace_Probe_Model(
			new ModelMetadata( 'local-probe', 'Local probe', array( CapabilityEnum::textGeneration() ), array( new SupportedOption( OptionEnum::functionDeclarations() ), new SupportedOption( OptionEnum::systemInstruction() ), new SupportedOption( OptionEnum::maxTokens() ) ) ),
			new ProviderMetadata( 'local-probe', 'Local probe', ProviderTypeEnum::server() )
		);
		return parent::prepare_builder( $builder->using_model( $this->probe ), $ability_names, $system_instruction );
	}
};
$generate = static function ( $history ) use ( $client ) {
	$message = $client->generate( $history, array( 'probe/read-code' ), 'Use the tool to read the verification code once. After receiving the result, answer with only the six digits.' );
	if ( is_wp_error( $message ) ) {
		WP_CLI::error( $message->get_error_message() );
	}
	return $message;
};
$history = array( new UserMessage( array( new MessagePart( 'What is the current verification code? Reply with the number only, no words or punctuation.' ) ) ) );
$history[] = $generate( $history );
$resolver = new WP_AI_Client_Ability_Function_Resolver( 'probe/read-code' );
$denied = ( new WP_AI_Client_Ability_Function_Resolver() )->execute_ability( $history[1]->getParts()[0]->getFunctionCall() );
probe_check( 'ability_not_allowed' === $denied->getResponse()['code'] && 0 === $reads, 'allowlist denial' );
$history[] = $resolver->execute_abilities( $history[1] );
probe_check( 1 === $reads, 'execution count' );
$answer = trim( $generate( $history )->getParts()[0]->getText() );
WP_CLI::log( 'Contains fixture value: ' . ( str_contains( $answer, $code ) ? 'yes' : 'no' ) );
probe_check( $code === $answer, 'wrong answer' );
WP_CLI::success( 'One WordPress read, matching random answer. Provider probe only.' );
