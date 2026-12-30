<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Response;
use Ace\ApiException;
use Ace\Application;
use Ace\ProblemDetails;
use Ace\RequestContext;

class ResponseTest extends TestCase
{
    public function test_json_method_outputs_valid_json_string(): void
    {
        $response = new Response();
        $payload = ['status' => 'success', 'data' => ['id' => 1]];

        ob_start();
        $response->json($payload, 200);
        $output = ob_get_clean();

        $this->assertJson($output);
        $decoded = json_decode($output, true);
        $this->assertEquals('success', $decoded['status']);
        $this->assertEquals(1, $decoded['data']['id']);
    }

    public function test_json_response_can_be_returned_with_status_and_headers(): void
    {
        $json = (new Response())->jsonResponse(
            ['status' => 'created'],
            201,
            ['X-Resource' => 'article']
        );

        $this->assertInstanceOf(\Ace\JsonResponse::class, $json);
        $this->assertSame(201, $json->statusCode());
        $this->assertSame('{"status":"created"}', $json->body());
        $this->assertSame('application/json; charset=utf-8', $json->headers()['Content-Type']);
        $this->assertSame('article', $json->headers()['X-Resource']);
    }

    public function test_problem_details_response_contains_standard_fields_and_safe_headers(): void
    {
        $_SERVER['REQUEST_URI'] = '/api/v1/books?search=hidden';
        $app = new Application(dirname(__DIR__, 2), [
            'api' => ['problem_base_url' => 'https://docs.example.test/problems/'],
        ]);
        RequestContext::reset('problem-request-123', $app->request);

        $response = ProblemDetails::render(
            status: 422,
            code: 'INVALID_INPUT',
            detail: 'The request could not be validated.',
            errors: ['title' => ['The title is required.']],
            meta: ['source' => 'validator'],
            headers: ['Retry-After' => 30, 'Content-Type' => 'text/plain'],
        );
        $payload = json_decode($response->body(), true);

        $this->assertSame(422, $response->statusCode());
        $this->assertSame('application/problem+json; charset=utf-8', $response->headers()['Content-Type']);
        $this->assertSame('problem-request-123', $response->headers()['X-Request-ID']);
        $this->assertSame('30', $response->headers()['Retry-After']);
        $this->assertSame('https://docs.example.test/problems/invalid-input', $payload['type']);
        $this->assertSame('Invalid Input', $payload['title']);
        $this->assertSame(422, $payload['status']);
        $this->assertSame('INVALID_INPUT', $payload['code']);
        $this->assertSame('The request could not be validated.', $payload['detail']);
        $this->assertSame('/api/v1/books', $payload['instance']);
        $this->assertSame(['title' => ['The title is required.']], $payload['errors']);
        $this->assertSame('validator', $payload['meta']['source']);
        $this->assertSame('problem-request-123', $payload['meta']['request_id']);
    }

    public function test_problem_details_send_maps_api_exception_fields(): void
    {
        $exception = new ApiException(
            404,
            'BOOK_NOT_FOUND',
            'The requested book was not found.',
            meta: ['resource' => 'book'],
            title: 'Book not found',
        );

        $response = ProblemDetails::send($exception, '/api/books/42');
        $payload = json_decode($response->body(), true);

        $this->assertSame(404, $response->statusCode());
        $this->assertSame('BOOK_NOT_FOUND', $payload['code']);
        $this->assertSame('Book not found', $payload['title']);
        $this->assertSame('/api/books/42', $payload['instance']);
        $this->assertSame('book', $payload['meta']['resource']);
    }

    public function test_no_content_sets_204(): void
    {
        $response = new Response();
        $response->noContent();
        $this->assertEquals(204, http_response_code());
    }

    public function test_download_throws_exception_if_file_missing(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionCode(404);

        $response = new Response();
        $response->download('non_existent_file_path_12345.pdf');
    }
}
