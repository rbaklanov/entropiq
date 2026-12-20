<?php

namespace App\Enums;

enum AdviceSource: string
{
    case Llm = 'llm';
    case Template = 'template';
}
