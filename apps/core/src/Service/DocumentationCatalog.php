<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class DocumentationCatalog
{
    private const CHAPTERS = [
        'inicio' => ['title' => 'Apresentação', 'description' => 'Escopo, públicos e situação da plataforma'],
        'arquitetura' => ['title' => 'Arquitetura e código', 'description' => 'Stack, serviços, controladores e frontend'],
        'dados-seguranca' => ['title' => 'Dados e segurança', 'description' => 'Empresas, permissões, credenciais e auditoria'],
        'integracoes' => ['title' => 'Integrações', 'description' => 'Banco de dados, API, WebService e CNPJ'],
        'manual-telas' => ['title' => 'Manual das telas', 'description' => 'Cadastros, conexão, compras e aprovações'],
        'operacao' => ['title' => 'Operação e implantação', 'description' => 'Ambientes, backup, publicação e diagnóstico'],
        'testes-limites' => ['title' => 'Testes e limites', 'description' => 'Evidências, critérios de aceite e pendências'],
        'inventario' => ['title' => 'Inventário técnico', 'description' => 'Arquivos, métodos, rotas e testes'],
        'desenvolvimento' => ['title' => 'Guia de desenvolvimento', 'description' => 'Ambiente, padrões, extensões e fluxo de entrega'],
        'contratos-dados' => ['title' => 'Dados e contratos', 'description' => 'Tabelas, JSON, estados, invariantes e integrações'],
        'diagnostico' => ['title' => 'Diagnóstico', 'description' => 'Playbooks para falhas, lentidão e recuperação'],
        'decisoes' => ['title' => 'Decisões arquiteturais', 'description' => 'Princípios, compromissos e evolução segura'],
    ];

    public function __construct(#[Autowire('%kernel.project_dir%')] private readonly string $projectDir) {}

    public function chapters(): array { return self::CHAPTERS; }

    public function html(string $chapter): ?string
    {
        if (!isset(self::CHAPTERS[$chapter])) { return null; }
        $path = $this->projectDir.'/resources/documentation/'.$chapter.'.html';
        if (!is_file($path)) { throw new \RuntimeException('Documentação não compilada. Execute scripts/build-documentation.ps1.'); }
        $html = file_get_contents($path);
        if ($html === false) { throw new \RuntimeException('Não foi possível ler a documentação.'); }
        return $html;
    }

    public function search(string $query): array
    {
        $query = trim(mb_substr($query, 0, 100));
        if (mb_strlen($query) < 2) { return []; }
        $terms = preg_split('/\s+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY);
        $results = [];
        foreach (self::CHAPTERS as $slug => $chapter) {
            $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($this->html($slug)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $haystack = mb_strtolower($chapter['title'].' '.$text);
            if (array_filter($terms, static fn ($term) => !str_contains($haystack, $term))) { continue; }
            $position = mb_stripos($text, $terms[0]);
            $start = max(0, ($position === false ? 0 : $position) - 60);
            $results[] = $chapter + ['slug' => $slug, 'excerpt' => ($start ? '…' : '').mb_substr($text, $start, 220).'…'];
        }
        return $results;
    }
}
