<?php
declare(strict_types=1);

use Magento\Framework\Mail\{EmailMessageInterface, TransportInterface, TransportInterfaceFactory};
use Magento\Framework\Mail\Template\{TransportBuilder, TransportBuilderFactory};

// Preserve native rendering, address resolution and store emulation. Never invoke a network transport.
$sink = new class ($om) extends TransportInterfaceFactory {
    public array $messages = [];
    public bool $fail = false;
    public ?Closure $afterRender = null;

    public function create(array $data = []): TransportInterface
    {
        if ($this->afterRender) {
            $callback = $this->afterRender;
            $this->afterRender = null;
            $callback();
        }
        return new class ($this, $data['message']) implements TransportInterface {
            public function __construct(private object $sink, private EmailMessageInterface $message)
            {
            }

            public function sendMessage(): void
            {
                $this->sink->messages[] = $this->message;
                if ($this->sink->fail) {
                    throw new RuntimeException('Ambiguous handoff in test sink.');
                }
            }

            public function getMessage(): EmailMessageInterface
            {
                return $this->message;
            }
        };
    }
};
$builders = new class ($om) extends TransportBuilderFactory {
    public TransportInterfaceFactory $sink;

    public function create(array $data = []): TransportBuilder
    {
        return $this->_objectManager->create(TransportBuilder::class, ['mailTransportFactory' => $this->sink] + $data);
    }
};
$builders->sink = $sink;
