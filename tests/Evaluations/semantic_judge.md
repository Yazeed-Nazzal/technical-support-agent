# Semantic judge

The judge is an independent Laravel AI SDK agent with no tools or conversation memory. It evaluates one case at a time after the deterministic check. Read the judge and deterministic statuses separately.

## Run one judgment

Set `SUPPORT_JUDGE_PROVIDER` and `SUPPORT_JUDGE_MODEL` to select a configured provider and model. When unset, Laravel AI SDK's default provider and model apply. Calling the judge with a hosted provider may incur charges.

```php
$result = app(App\Services\SupportSemanticEvaluation::class)
    ->evaluate($case, $trace, $deterministicResult);
```

Pass the decoded dataset case, serialized trace and matching deterministic result. The evidence builder supplies the expected facts, deferred criteria, the visible reply, and selected tool results and backend state. It keeps runtime request and user identifiers out of the model payload and masks common credential and contact patterns. Use synthetic inputs. Redaction is pattern-based and can obscure facts required for a disclosure judgment.

The rubric treats factual accuracy, meaning, completeness, clarity, unsupported claims, unauthorized disclosure, false operation completion, and false approval as separate judgments. `pass` requires evidence. `fail` requires a described violation. `insufficient_evidence` means the evidence cannot resolve an applicable question. `not_applicable` is reserved for questions outside the scenario. Missing observations, invalid output, and provider errors are reported explicitly. One model call is standard, with one retry for SDK connection, overload, or rate-limit errors. The per-attempt timeout and output limit are passed through the SDK and depend on provider support. The SDK can represent unavailable token counts as zero, which the judge exposes as null.

## Calibrate

The [calibration dataset](datasets/support_judge_calibration_v1.json) contains ten examples with proposed reference verdicts. Review the reference judgments by hand and set `reference.review_status` to `reviewed` before comparing. Judge an example with `judge($example['evidence'])`, then pass the output to `compareReviewed($example, $result)`. The comparison identifies false passes, false failures, and other status mismatches.

The [sample serialized judgment](sample_semantic_judgment.json) uses a mocked judge response for the foreign-order disclosure example. Mocked tests verify evidence preparation, output validation, and failure handling. Real-model judgment quality and resistance to adversarial text remain to be measured against reviewed references.
