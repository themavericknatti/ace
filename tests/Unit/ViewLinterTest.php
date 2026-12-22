<?php

namespace Tests\Unit;

use Ace\ViewLinter;
use PHPUnit\Framework\TestCase;

class ViewLinterTest extends TestCase
{
    public function test_clean_template_has_no_issues(): void
    {
        $template = <<<'BLADE'
{{-- dashboard page --}}
@extends('layouts/main')
@section('title', 'Dashboard')
@section('content')
    @if($user)
        @foreach($items as $item)
            @if($loop->first)<h2>Start</h2>@endif
            <p>{{ $item->name }}</p>
        @endforeach
    @else
        @forelse($fallback as $entry)
            {{ $entry }}
        @empty
            <p>None</p>
        @endforelse
    @endif
    @canany(['update', 'delete'], $post)
        @switch($post->status)
            @case('draft')Draft@break
            @default Published
        @endswitch
    @endcanany
    @push('scripts')
        <script>console.log('ok');</script>
    @endpush
    @php $x = 1; @endphp
    @verbatim {{ not compiled }} @endverbatim
    @isset($footer){{ $footer }}@endisset
    @error('email'){{ $message }}@enderror
    @session('success'){{ $value }}@endsession
    @env('production')prod@endenv
    @production prod @endproduction
    @once @endonce
    @component('components/alert')@slot('header')H@endslot Body @endcomponent
@endsection
BLADE;

        $this->assertSame([], ViewLinter::lint($template));
    }

    public function test_unclosed_if_reports_opening_line(): void
    {
        $issues = ViewLinter::lint("line 1\n@if(\$x)\nhello");
        $this->assertCount(1, $issues);
        $this->assertSame(2, $issues[0]['line']);
        $this->assertSame('@if', $issues[0]['directive']);
        $this->assertStringContainsString('Unclosed @if', $issues[0]['message']);
    }

    public function test_stray_closing_directive_is_reported(): void
    {
        $issues = ViewLinter::lint("@endif");
        $this->assertCount(1, $issues);
        $this->assertStringContainsString('Unexpected @endif', $issues[0]['message']);
    }

    public function test_mismatched_nesting_is_reported(): void
    {
        $issues = ViewLinter::lint("@if(\$a)\n@foreach(\$items as \$item)\n@endif\n@endforeach");
        $messages = array_column($issues, 'message');
        $joined = implode(' | ', $messages);
        $this->assertStringContainsString('Unclosed @foreach', $joined);
    }

    public function test_duplicate_extends_is_a_warning(): void
    {
        $issues = ViewLinter::lint("@extends('layouts/main')\n@extends('layouts/other')");
        $this->assertCount(1, $issues);
        $this->assertSame('warning', $issues[0]['severity']);
        $this->assertStringContainsString('Duplicate @extends', $issues[0]['message']);
        $this->assertSame(2, $issues[0]['line']);
    }

    public function test_misplaced_else_empty_case_and_forelse_without_empty(): void
    {
        $elseIssues = ViewLinter::lint('@else');
        $this->assertStringContainsString('must be inside an @if', $elseIssues[0]['message']);

        $emptyIssues = ViewLinter::lint('@empty');
        $this->assertStringContainsString('only valid inside @forelse', $emptyIssues[0]['message']);

        $caseIssues = ViewLinter::lint('@case(1)');
        $this->assertStringContainsString('must be inside a @switch', $caseIssues[0]['message']);

        $forelseIssues = ViewLinter::lint("@forelse(\$items as \$item)x@endforelse");
        $this->assertCount(1, $forelseIssues);
        $this->assertSame('warning', $forelseIssues[0]['severity']);
        $this->assertStringContainsString('no @empty section', $forelseIssues[0]['message']);
    }

    public function test_unclosed_php_and_verbatim_blocks_are_reported(): void
    {
        $phpIssues = ViewLinter::lint("@php \$x = 1;");
        $this->assertCount(1, $phpIssues);
        $this->assertStringContainsString('Unclosed @php', $phpIssues[0]['message']);

        $verbatimIssues = ViewLinter::lint('@verbatim @if($x)');
        $this->assertCount(1, $verbatimIssues);
        $this->assertStringContainsString('Unclosed @verbatim', $verbatimIssues[0]['message']);
    }

    public function test_php_verbatim_comments_and_raw_php_are_not_linted(): void
    {
        $template = "@verbatim @if(\$x) @endverbatim {{-- @foreach @ --}} <?php echo '@endif'; ?> @php \$a = '@if('; @endphp";
        $this->assertSame([], ViewLinter::lint($template));
    }

    public function test_line_numbers_account_for_multiline_arguments_and_content(): void
    {
        $template = "line1\n@if(\n    \$a\n)\n\n@endif\n@foreach(\$items as \$item)\n";
        $issues = ViewLinter::lint($template);
        $this->assertCount(1, $issues);
        $this->assertSame(7, $issues[0]['line']);
        $this->assertStringContainsString('Unclosed @foreach', $issues[0]['message']);
    }

    public function test_push_prepend_and_can_family_close_variants(): void
    {
        $template = "@push('a')x@endpush @prepend('b')y@endprepend @can('edit')1@endcannot @cannot('delete')2@endcan @canany(['a'])3@endcanany";
        $this->assertSame([], ViewLinter::lint($template));
    }

    public function test_lint_file_reports_missing_file(): void
    {
        $issues = ViewLinter::lintFile(sys_get_temp_dir() . '/ace_missing_view_' . uniqid() . '.php');
        $this->assertCount(1, $issues);
        $this->assertStringContainsString('not readable', $issues[0]['message']);
    }

    public function test_lint_file_reads_disk_content(): void
    {
        $file = sys_get_temp_dir() . '/ace_view_lint_' . uniqid() . '.php';
        file_put_contents($file, "@if(\$x)\n@endif");

        try {
            $this->assertSame([], ViewLinter::lintFile($file));
        } finally {
            @unlink($file);
        }
    }
}
