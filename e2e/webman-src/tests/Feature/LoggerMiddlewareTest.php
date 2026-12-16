<?php

test('HttpRequestLogMiddleware 将请求写入 httpRequest channel 日志', function () {
    $this->get('/echo/get?foo=log-check')->assertOk();

    $content = e2e_wait_for_log_content(
        $this->webmanRuntimePath(),
        'httpRequest',
        ['GET:/echo/get', 'foo=log-check'],
    );

    expect($content)->toContain('foo=log-check');
});

test('日志包含 RequestTraceProcessor 生成的 traceId', function () {
    $traceId = $this->getJson('/echo/session')->json('traceId');

    $content = e2e_wait_for_log_content(
        $this->webmanRuntimePath(),
        'httpRequest',
        $traceId,
    );

    expect($content)->toContain($traceId);
});
