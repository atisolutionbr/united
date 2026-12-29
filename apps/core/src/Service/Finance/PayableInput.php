<?php

declare(strict_types=1);

namespace App\Service\Finance;

use InvalidArgumentException;

final class PayableInput
{
    public static function field(array $input, string $key, string $label, int $max): string
    {
        $text = trim(is_string($input[$key] ?? null) ? $input[$key] : '');
        if ($text === '' || mb_strlen($text) > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', $text)) {
            throw new InvalidArgumentException("Preencha $label com até $max caracteres.");
        }
        return $text;
    }

    public static function code(array $input, string $key, string $label, int $max, bool $numeric = false): string
    {
        $value = self::field($input, $key, $label, $max);
        if ($numeric ? (!ctype_digit($value) || (int) $value < 1) : !preg_match('~^[A-Za-z0-9][A-Za-z0-9./_-]*$~D', $value)) {
            throw new InvalidArgumentException("Confira o código de $label no ERP.");
        }
        return $numeric ? ltrim($value, '0') : $value;
    }

    public static function category(array $input, bool $senior): array
    {
        return [
            'name' => self::field($input, 'name', 'nome da categoria', 90),
            'account' => self::code($input, 'account', 'conta financeira', $senior ? 7 : 40, $senior),
            'title_type' => self::code($input, 'title_type', 'tipo de título', $senior ? 3 : 30),
            'transaction_code' => self::code($input, 'transaction_code', 'transação de entrada', $senior ? 5 : 30),
        ];
    }

    public const PAYMENT_METHODS = ['pix'=>'Pix','boleto'=>'Boleto bancário','transfer'=>'Transferência bancária','debit'=>'Débito em conta','other'=>'Outra'];

    public static function payment(array $input): array
    {
        $method=$input['payment_method']??'';
        if (!is_string($method) || ($method!=='' && !isset(self::PAYMENT_METHODS[$method]))) {
            throw new InvalidArgumentException('Selecione uma forma de pagamento da lista.');
        }
        $payment=['payment_method'=>$method];
        foreach (['bank'=>100,'agency'=>30,'bank_account'=>40,'pix_key'=>150,'observation'=>137] as $key=>$limit) {
            $v=$input[$key]??'';
            if (!is_string($v)) throw new InvalidArgumentException('Revise os dados de pagamento.');
            $payment[$key]=trim($v)==='' ? '' : self::field($input,$key,$key==='observation'?'a observação':'os dados de pagamento',$limit);
        }
        return $payment;
    }

    public static function title(array $input, bool $senior, string $today): array
    {
        $document = self::field($input,'document','documento',100);
        $expense = self::expense([
            'reference'=>$input['reference'] ?? null, 'due'=>$input['due'] ?? null,
            'amount'=>$input['amount'] ?? null, 'issued'=>$today,
            // GravarTitulosCP_4 has obsTcp, but no numDoc on the title.
            'description'=>'Documento '.$document.(trim((string)($input['observation']??''))!=='' ? ' · '.trim($input['observation']) : ''),
        ],$senior,$today);
        return $expense + ['document'=>$document];
    }

    public static function expense(array $input, bool $senior, string $today): array
    {
        $value = self::field($input, 'amount', 'valor', 22);
        if (str_contains($value, ',') && preg_match('/^\d{1,3}(\.\d{3})+,\d{1,2}$/D', $value)) {
            $value = str_replace('.', '', $value);
        }
        if (!preg_match('/^(\d{1,13})(?:[,.](\d{1,2}))?$/D', $value, $parts)) {
            throw new InvalidArgumentException('Informe um valor em reais com até duas casas decimais.');
        }
        $amount = (int) $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
        if ($amount === '0.00') {
            throw new InvalidArgumentException('O valor deve ser maior que zero.');
        }
        foreach (['issued', 'due'] as $key) {
            $date = self::field($input, $key, 'emissão e vencimento', 10);
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date || $date !== $input[$key] || $date < '0001-01-01') {
                throw new InvalidArgumentException('Confira as datas de emissão e vencimento.');
            }
        }
        if ($input['issued'] > $today || $input['due'] < $input['issued']) {
            throw new InvalidArgumentException('A emissão não pode ser futura nem posterior ao vencimento.');
        }
        return [
            'reference' => strtoupper(self::code($input, 'reference', 'número do título', $senior ? 15 : 40)),
            'amount' => $amount, 'issued' => $input['issued'], 'due' => $input['due'],
            'description' => self::field($input, 'description', 'descrição da despesa', 250),
        ];
    }
}
