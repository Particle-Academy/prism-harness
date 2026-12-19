<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

/** Content-free reasons that leave admission conservative rather than refusing it. */
enum CallBudgetDiagnostic: string
{
    case ProjectedImageFormatUnknown = 'projected_image_format_unknown';
    /** A host MediaInspector threw or reported an unusable count; it was ignored (G-391.1). */
    case MediaInspectorFailed = 'media_inspector_failed';
    /** A host InputTokenCounter threw or reported an unusable count; the structural bound stands. */
    case InputCounterFailed = 'input_counter_failed';
    /** The model's contextWindowTokens capped the call's input bound. */
    case InputWindowBound = 'input_window_bound';
    /** Actual input or cost exceeded the reservation: charged in full, the run's further calls refused. */
    case BudgetOverrun = 'budget_overrun';
}
