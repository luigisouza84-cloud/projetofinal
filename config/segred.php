<?php
declare(strict_types=1);

/*
 * Configure sua chave NOVA da OpenRouter aqui ou defina OPENROUTER_API_KEY
 * nas variáveis de ambiente do PHP/Apache.
 *
 * A chave que estava no arquivo enviado foi exposta no pacote compartilhado.
 * Revogue-a no painel da OpenRouter e gere outra antes de usar o assistente.
 */
return [
    'openrouter_api_key' => getenv('OPENROUTER_API_KEY') ?: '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',
    'openrouter_model'   => getenv('OPENROUTER_MODEL') ?: 'openai/gpt-4o-mini',
    'site_url'           => 'http://localhost/Projeto_final_pasta/',
    'site_name'          => 'Controle de Estoque e Vendas',
    'debug'              => true, // mostra o erro real da OpenRouter no chat; use false em produção
];
