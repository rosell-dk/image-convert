# Development

## Setting up the environment.

First, clone the repository:
```
cd whatever/folder/you/want
git clone https://github.com/rosell-dk/image-convert.git
```

Then install the dev tools with composer:

```
composer install
```

If you don't have composer yet:
- Get it ([download phar](https://getcomposer.org/composer.phar) and move it to /usr/local/bin/composer)
- PS: PHPUnit requires php-xml, php-mbstring and php-curl. To install: `sudo apt install php-xml php-mbstring curl php-curl`


## Unit Testing
To run all the unit tests do this:
```
composer test
```
This also runs tests on the builds.


Individual test files can be executed like this:
```
composer phpunit tests/Convert/Converters/EwwwTest.php
```

Generated conversion outputs are written to `sys_get_temp_dir()` via
`ConverterTestHelper::getTempDestination()`, so running the tests does not modify tracked
fixtures in `tests/images/`.


## Coding styles
ImageConvert complies with the [PSR-2](https://www.php-fig.org/psr/psr-2/) coding standard.

To validate coding style of all files, do this:
```
composer phpcs src
```

To automatically fix the coding style of all files, using [PHP_CodeSniffer](https://github.com/squizlabs/PHP_CodeSniffer), do this:
```
composer phpcbf src
```

## Running all tests in one command
The following script runs the unit tests, checks the coding styles, validates `composer.json` and runs the builds.
Run this before pushing anything to github. "ci" btw stands for *continuous integration*.
```
composer ci
```

## Generating api docs
Install phpdox and run it in the project root:
```
phpdox
```

## Committing
Before committing, first make sure to:
- run `composer ci`

## Releasing
Before releasing:
- Make sure that ci build is successful

When releasing:
- consider updating the require in the composer file in libraries that uses image-convert (ie `webp-express`, when it has migrated to image-convert)
