<?php

declare(strict_types=1);

namespace app\controllers;

use App\CartCalculator;
use App\Catalog;
use App\ValidationException;
use yii\web\Controller;
use yii\web\Response;

final class CartController extends Controller
{
    public $enableCsrfValidation = false;

    public function actionIndex(): string
    {
        \Yii::$app->response->format = Response::FORMAT_HTML;

        return $this->renderPartial('cart');
    }

    public function actionCalculate(): array
    {
        $request = \Yii::$app->request;
        $payload = $request->getBodyParams();
        if (!is_array($payload)) {
            $payload = [];
        }

        try {
            $catalog = new Catalog(\Yii::getAlias('@app/data/catalog.json'));
            $result = (new CartCalculator($catalog))->calculate(
                $payload,
                new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')),
            );

            \Yii::$app->response->setStatusCode(200);

            return $result;
        } catch (ValidationException $e) {
            \Yii::$app->response->setStatusCode(422);

            return ['error' => 'validation_failed', 'fields' => $e->errors()];
        }
    }
}
